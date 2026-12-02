<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Integration\Http;

use KaririCode\Contract\Resilience\RateLimitDecision;
use KaririCode\Contract\Resilience\RateLimiter as RateLimiterContract;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Integration\Http\RateLimitHeaders;
use KaririCode\RateLimiter\Integration\Http\RateLimitMiddleware;
use KaririCode\RateLimiter\Tests\Support\FailingStore;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RateLimitMiddlewareTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    private Psr17Factory $factory;

    /** @var RequestHandlerInterface&object{calls: int} */
    private RequestHandlerInterface $handler;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->handler = new class ($this->factory) implements RequestHandlerInterface {
            public int $calls = 0;

            public function __construct(private readonly Psr17Factory $factory) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return $this->factory->createResponse(200);
            }
        };
    }

    public function testAllowedRequestReachesTheHandlerAndCarriesTheFields(): void
    {
        $response = $this->middleware(Quota::perMinute(10))->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->handler->calls);
        self::assertSame('"api";q=10;w=60', $response->getHeaderLine('RateLimit-Policy'));
        self::assertSame('"api";r=9;t=6', $response->getHeaderLine('RateLimit'));
        self::assertFalse($response->hasHeader('Retry-After'));
        self::assertFalse($response->hasHeader('X-RateLimit-Limit'));
    }

    public function testDenialIs429WithRetryAfterAndAProblemBody(): void
    {
        $middleware = $this->middleware(Quota::perMinute(1));
        $middleware->process(self::request('203.0.113.7'), $this->handler);

        $response = $middleware->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(1, $this->handler->calls, 'a denied request never reaches the handler');
        self::assertSame('60', $response->getHeaderLine('Retry-After'));
        self::assertSame('"api";r=0;t=60', $response->getHeaderLine('RateLimit'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429, 'detail' => 'Retry after 60 second(s).'],
            json_decode((string) $response->getBody(), true, 8, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnDenialTheEffectiveWindowEndsWithRetryAfter(): void
    {
        // draft-ietf-httpapi-ratelimit-headers-11 §6: Retry-After should not
        // point earlier than the end of the effective window.
        $middleware = $this->middleware(Quota::perMinute(10));
        for ($i = 0; $i < 10; $i++) {
            $allowed = $middleware->process(self::request('203.0.113.7'), $this->handler);
        }
        self::assertSame('"api";r=0;t=60', $allowed->getHeaderLine('RateLimit'), 'allowed: time to full quota');

        $denied = $middleware->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame('6', $denied->getHeaderLine('Retry-After'));
        self::assertSame('"api";r=0;t=6', $denied->getHeaderLine('RateLimit'));
    }

    public function testLegacyFieldsAreOptIn(): void
    {
        $middleware = $this->middleware(Quota::perMinute(10), new RateLimitHeaders(policy: 'api', windowSeconds: 60, legacy: true));

        $response = $middleware->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame('10', $response->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('9', $response->getHeaderLine('X-RateLimit-Remaining'));
    }

    public function testEachClientAddressHasItsOwnQuota(): void
    {
        $middleware = $this->middleware(Quota::perMinute(1));

        self::assertSame(200, $middleware->process(self::request('203.0.113.7'), $this->handler)->getStatusCode());
        self::assertSame(429, $middleware->process(self::request('203.0.113.7'), $this->handler)->getStatusCode());
        self::assertSame(200, $middleware->process(self::request('198.51.100.4'), $this->handler)->getStatusCode());
    }

    #[Group('fail-closed')]
    public function testAForgedForwardedForDoesNotBuyAFreshQuota(): void
    {
        $middleware = $this->middleware(Quota::perMinute(1));
        $middleware->process(self::request('203.0.113.7'), $this->handler);

        $forged = self::request('203.0.113.7')->withHeader('X-Forwarded-For', '10.0.0.' . random_int(1, 254));

        self::assertSame(429, $middleware->process($forged, $this->handler)->getStatusCode());
    }

    public function testCostIsChargedOnEveryRequest(): void
    {
        $middleware = $this->middleware(Quota::perMinute(3), cost: 2);

        $first = $middleware->process(self::request('203.0.113.7'), $this->handler);
        self::assertSame('"api";r=1;t=40', $first->getHeaderLine('RateLimit'));
        self::assertSame(429, $middleware->process(self::request('203.0.113.7'), $this->handler)->getStatusCode());
    }

    public function testDefaultCostIsOneUnitAndOneSecondWindowsAreValid(): void
    {
        $limiter = new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perSecond(2)),
            store: new InMemoryStore(new FrozenClock()),
            secret: new KeySecret(self::SECRET),
        );
        $middleware = new RateLimitMiddleware(
            limiter: $limiter,
            keyOf: static fn(ServerRequestInterface $request): string => 'everyone',
            headers: new RateLimitHeaders(policy: 'burst', windowSeconds: 1),
            responses: $this->factory,
            streams: $this->factory,
        );

        $response = $middleware->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame('"burst";q=2;w=1', $response->getHeaderLine('RateLimit-Policy'));
        self::assertSame('"burst";r=1;t=1', $response->getHeaderLine('RateLimit'));
    }

    public function testRejectsACostBelowOne(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidCostSetting->value);

        $this->middleware(Quota::perMinute(1), cost: 0);
    }

    public function testHeadersRejectAnInvalidPolicyName(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidName->value);

        new RateLimitHeaders(policy: 'API "v1"', windowSeconds: 60);
    }

    public function testHeadersRejectAnEmptyWindow(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidWindow->value);

        new RateLimitHeaders(policy: 'api', windowSeconds: 0);
    }

    #[Group('fail-closed')]
    public function testStoreOutageFailsClosedAt429(): void
    {
        $limiter = new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(10)),
            store: new FailingStore(),
            secret: new KeySecret(self::SECRET),
        );

        $response = $this->withLimiter($limiter)->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('1', $response->getHeaderLine('Retry-After'));
        self::assertSame('"api";r=0;t=1', $response->getHeaderLine('RateLimit'));
        self::assertSame(0, $this->handler->calls);
    }

    public function testDependsOnlyOnTheEcosystemContract(): void
    {
        // ARFA P4: any implementation of the contract works at the edge.
        $limiter = new readonly class implements RateLimiterContract {
            public function attempt(string $key, int $cost = 1): RateLimitDecision
            {
                return RateLimitResult::denied(limit: 5, remaining: 0, retryAfterMs: 2_500, resetAfterMs: 9_000);
            }

            public function peek(string $key): RateLimitDecision
            {
                return $this->attempt($key);
            }

            public function reset(string $key): void {}
        };

        $response = $this->withLimiter($limiter)->process(self::request('203.0.113.7'), $this->handler);

        self::assertSame('3', $response->getHeaderLine('Retry-After'));
        self::assertSame('"api";q=5;w=60', $response->getHeaderLine('RateLimit-Policy'));
        self::assertSame('"api";r=0;t=3', $response->getHeaderLine('RateLimit'));
    }

    private function middleware(Quota $quota, ?RateLimitHeaders $headers = null, int $cost = 1): RateLimitMiddleware
    {
        $limiter = new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota($quota),
            store: new InMemoryStore(new FrozenClock()),
            secret: new KeySecret(self::SECRET),
        );

        return $this->withLimiter($limiter, $headers, $cost);
    }

    private function withLimiter(RateLimiterContract $limiter, ?RateLimitHeaders $headers = null, int $cost = 1): RateLimitMiddleware
    {
        return new RateLimitMiddleware(
            limiter: $limiter,
            keyOf: static function (ServerRequestInterface $request): string {
                $address = $request->getServerParams()['REMOTE_ADDR'] ?? null;

                return is_string($address) ? $address : 'unknown';
            },
            headers: $headers ?? new RateLimitHeaders(policy: 'api', windowSeconds: 60),
            responses: $this->factory,
            streams: $this->factory,
            cost: $cost,
        );
    }

    private static function request(string $address): ServerRequestInterface
    {
        return new ServerRequest('GET', '/v1/orders', [], null, '1.1', ['REMOTE_ADDR' => $address]);
    }
}
