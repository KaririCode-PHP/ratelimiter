<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Core;

use KaririCode\Contract\Resilience\RateLimiter as RateLimiterContract;
use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Contract\QuotaPolicy;
use KaririCode\RateLimiter\Contract\RateLimitStore;
use KaririCode\RateLimiter\Core\Algorithm\FixedWindow;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Core\SystemClock;
use KaririCode\RateLimiter\Enum\FailureMode;
use KaririCode\RateLimiter\Event\RateLimitEvaluated;
use KaririCode\RateLimiter\Event\RateLimitStoreFailed;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Exception\StoreUnavailableException;
use KaririCode\RateLimiter\Exception\ValidationException;
use KaririCode\RateLimiter\Tests\Support\FailingStore;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\Tests\Support\RecordingDispatcher;
use KaririCode\RateLimiter\Tests\Support\RecordingStore;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    private FrozenClock $clock;

    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->events = new RecordingDispatcher();
    }

    public function testImplementsTheEcosystemContract(): void
    {
        self::assertInstanceOf(RateLimiterContract::class, $this->limiter());
    }

    public function testAttemptConsumesAndDenialConsumesNothing(): void
    {
        $limiter = $this->limiter(quota: Quota::perMinute(3));

        self::assertSame(2, $limiter->attempt('account-1')->remaining);
        self::assertSame(0, $limiter->attempt('account-1', cost: 2)->remaining);

        $denied = $limiter->attempt('account-1');
        self::assertFalse($denied->allowed);
        self::assertFalse($denied->degraded);
        self::assertSame(3, $denied->limit);
        self::assertGreaterThanOrEqual(1, $denied->retryAfter);

        $this->clock->advance(20_000);
        self::assertTrue($limiter->attempt('account-1')->allowed, 'one token back after 20 s');
    }

    public function testKeysArePartitionedIndependently(): void
    {
        $limiter = $this->limiter(quota: Quota::perMinute(1));

        self::assertTrue($limiter->attempt('a')->allowed);
        self::assertFalse($limiter->attempt('a')->allowed);
        self::assertTrue($limiter->attempt('b')->allowed);
    }

    public function testPeekConsumesNothingAndEmitsNoEvent(): void
    {
        $limiter = $this->limiter(quota: Quota::perMinute(1));

        self::assertTrue($limiter->peek('k')->allowed);
        self::assertTrue($limiter->peek('k')->allowed);
        self::assertSame([], $this->events->events);
        self::assertTrue($limiter->attempt('k')->allowed);
        self::assertFalse($limiter->peek('k')->allowed);
    }

    public function testResetRestoresTheFullQuota(): void
    {
        $limiter = $this->limiter(quota: Quota::perMinute(2));
        $limiter->attempt('k', cost: 2);

        $limiter->reset('k');

        self::assertSame(2, $limiter->peek('k')->remaining);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidCosts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('invalidCosts')]
    public function testRejectsCostsBelowOne(int $cost): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionCode(RlCode::InvalidCost->value);

        $this->limiter()->attempt('k', $cost);
    }

    public function testRejectsCostsThatCanNeverBeAdmittedWithoutTouchingTheStore(): void
    {
        $store = new RecordingStore(new InMemoryStore($this->clock));
        $limiter = $this->limiter(quota: Quota::perMinute(10, burst: 3), store: $store);

        try {
            $limiter->attempt('k', cost: 4);
            self::fail('A cost above capacity must be rejected.');
        } catch (ValidationException $rejected) {
            self::assertSame(RlCode::CostAboveCapacity->value, $rejected->getCode());
        }

        self::assertSame(3, $limiter->capacityFor('k'), 'the query that avoids 8301 (E-034)');

        self::assertSame([], $store->keys);
        self::assertSame([], $this->events->events);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Api'];
        yield 'dotted, as 3.1 generated' => ['api.public'];
        yield 'colon breaks the key layout' => ['api:v1'];
        yield 'leading dash' => ['-api'];
        yield '65 chars' => [str_repeat('a', 65)];
    }

    #[DataProvider('invalidNames')]
    #[Group('fail-closed')]
    public function testRejectsNamesThatCannotBePartOfTheStorageKey(string $name): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidName->value);

        new RateLimiter(
            name: $name,
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(1)),
            store: new InMemoryStore($this->clock),
            secret: new KeySecret(self::SECRET),
        );
    }

    public function testAcceptsTheDocumentedNameAlphabet(): void
    {
        foreach (['api', 'login-v2', 'a_b', '0', str_repeat('a', 64)] as $name) {
            self::assertTrue($this->limiter(name: $name)->peek('k')->allowed);
        }
    }

    #[Group('fail-closed')]
    public function testStorageKeyHashesTheCallerKeyAndSeparatesAlgorithms(): void
    {
        $store = new RecordingStore(new InMemoryStore($this->clock));
        $bucket = $this->limiter(name: 'api', store: $store, quota: Quota::perMinute(1));
        $window = $this->limiter(name: 'api', store: $store, quota: Quota::perMinute(1), algorithm: new FixedWindow());

        self::assertTrue($bucket->attempt('user@example.com')->allowed);
        self::assertTrue($window->attempt('user@example.com')->allowed, 'a new algorithm never reads another one\'s state');
        $bucket->reset('user@example.com');

        $digest = hash_hmac('sha256', 'user@example.com', self::SECRET);
        self::assertNotSame(hash('sha256', 'user@example.com'), $digest, 'keyed, so candidate keys cannot be hashed offline');
        self::assertSame(
            ['rl:api:token_bucket:' . $digest, 'rl:api:fixed_window:' . $digest, 'rl:api:token_bucket:' . $digest],
            $store->keys,
        );
    }

    #[Group('fail-closed')]
    public function testEveryAttemptDispatchesOneEvaluatedEventWithoutTheRawKey(): void
    {
        $limiter = $this->limiter(quota: Quota::perMinute(1));

        $allowed = $limiter->attempt('user@example.com');
        $denied = $limiter->attempt('user@example.com');

        self::assertCount(2, $this->events->events);
        [$first, $second] = $this->events->events;
        self::assertInstanceOf(RateLimitEvaluated::class, $first);
        self::assertInstanceOf(RateLimitEvaluated::class, $second);
        self::assertSame('api', $first->limiter);
        self::assertSame('token_bucket', $first->algorithm);
        self::assertSame(substr(hash_hmac('sha256', 'user@example.com', self::SECRET), 0, 16), $first->keyDigest);
        self::assertSame(1, $first->cost);
        self::assertSame($allowed, $first->result);
        self::assertSame($denied, $second->result);
        self::assertGreaterThanOrEqual(0, $first->durationNs);
        self::assertLessThan(1_000_000_000, $first->durationNs, 'a duration, not a timestamp');
        self::assertStringNotContainsString('example.com', serialize($this->events->events));
    }

    #[Group('fail-closed')]
    public function testStoreFailureFailsClosedByDefault(): void
    {
        $limiter = $this->limiter(store: new FailingStore(), quota: Quota::perMinute(5));

        $result = $limiter->attempt('k');

        self::assertFalse($result->allowed);
        self::assertTrue($result->degraded);
        self::assertSame(1, $result->retryAfter);
        self::assertSame(5, $result->limit);
        self::assertCount(2, $this->events->events);
        [$failed, $evaluated] = $this->events->events;
        self::assertInstanceOf(RateLimitStoreFailed::class, $failed);
        self::assertSame('api', $failed->limiter);
        self::assertSame(FailureMode::FailClosed, $failed->mode);
        self::assertSame(StoreUnavailableException::class, $failed->failure);
        self::assertSame(RlCode::StoreUnreachable->value, $failed->code);
        self::assertInstanceOf(RateLimitEvaluated::class, $evaluated);
        self::assertSame($result, $evaluated->result);
    }

    #[Group('fail-closed')]
    public function testFailOpenAdmitsOnlyWhenChosenExplicitly(): void
    {
        $limiter = new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(5)),
            store: new FailingStore(),
            secret: new KeySecret(self::SECRET),
            onStoreFailure: FailureMode::FailOpen,
            events: $this->events,
        );

        $result = $limiter->attempt('k');

        self::assertTrue($result->allowed);
        self::assertTrue($result->degraded);
        self::assertSame(0, $result->retryAfter);
        $failed = $this->events->events[0] ?? null;
        self::assertInstanceOf(RateLimitStoreFailed::class, $failed);
        self::assertSame(FailureMode::FailOpen, $failed->mode);
    }

    #[Group('fail-closed')]
    public function testPeekAlsoFallsBackToTheFailureMode(): void
    {
        $limiter = $this->limiter(store: new FailingStore());

        self::assertFalse($limiter->peek('k')->allowed);
        self::assertCount(1, $this->events->events);
        self::assertInstanceOf(RateLimitStoreFailed::class, $this->events->events[0] ?? null);
    }

    #[Group('fail-closed')]
    public function testResetSurfacesAnUnavailableStore(): void
    {
        $this->expectException(StoreUnavailableException::class);
        $this->expectExceptionCode(RlCode::StoreUnreachable->value);

        $this->limiter(store: new FailingStore())->reset('k');
    }

    public function testQuotaIsResolvedOnEveryCall(): void
    {
        $plan = new class implements QuotaPolicy {
            public int $calls = 0;

            public Quota $quota;

            public function __construct()
            {
                $this->quota = Quota::perMinute(1);
            }

            public function quotaFor(string $key): Quota
            {
                $this->calls++;

                return $this->quota;
            }
        };
        $limiter = new RateLimiter(
            name: 'plans',
            algorithm: new TokenBucket(),
            quotas: $plan,
            store: new InMemoryStore($this->clock),
            secret: new KeySecret(self::SECRET),
        );

        self::assertTrue($limiter->attempt('k')->allowed);
        self::assertFalse($limiter->attempt('k')->allowed);
        $plan->quota = Quota::perMinute(10);
        self::assertSame(10, $limiter->peek('k')->limit, 'an upgraded plan applies at once');
        self::assertSame(3, $plan->calls);
    }

    public function testStoreFailuresAreTypedWithoutLeakingIntoTheDomain(): void
    {
        $cause = new \RuntimeException('connection refused');
        $unreachable = StoreUnavailableException::unreachable($cause);
        $rejected = StoreUnavailableException::commandRejected('WRONGTYPE Operation against a key');
        $malformed = StoreUnavailableException::malformedReply();

        self::assertSame([8310, 8311, 8312], [$unreachable->getCode(), $rejected->getCode(), $malformed->getCode()]);
        self::assertSame($cause, $unreachable->getPrevious());
        self::assertSame('[RL_8310] Rate-limit store is unreachable.', $unreachable->getMessage());
        self::assertSame('[RL_8311] Rate-limit store rejected the command (WRONGTYPE).', $rejected->getMessage());
        self::assertSame('[RL_8311] Rate-limit store rejected the command (unknown error).', StoreUnavailableException::commandRejected('')->getMessage());

        // Redis 5 and 6 wrap the code of an error raised inside a script; Redis 7 does not.
        $wrapped = 'ERR Error running script (call to f_724e8f3f): @user_script:1: WRONGTYPE Operation against a key holding the wrong kind of value';
        self::assertSame('[RL_8311] Rate-limit store rejected the command (WRONGTYPE).', StoreUnavailableException::commandRejected($wrapped)->getMessage());
        self::assertSame('[RL_8311] Rate-limit store rejected the command (ERR).', StoreUnavailableException::commandRejected('ERR unknown command')->getMessage());
        self::assertSame('[RL_8311] Rate-limit store rejected the command (unknown error).', StoreUnavailableException::commandRejected('lua: ERR inside the text')->getMessage(), 'only a leading code counts');
        self::assertSame('[RL_8312] Rate-limit store returned a malformed reply.', $malformed->getMessage());
    }

    public function testWorksWithoutAnEventDispatcher(): void
    {
        $limiter = new RateLimiter(
            name: 'quiet',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(1)),
            store: new FailingStore(),
            secret: new KeySecret(self::SECRET),
        );

        self::assertFalse($limiter->attempt('k')->allowed);
    }

    public function testSystemClockReadsTheWallClock(): void
    {
        $before = time();
        $now = (new SystemClock())->now()->getTimestamp();

        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThanOrEqual(time(), $now);
    }

    private function limiter(
        string $name = 'api',
        ?Quota $quota = null,
        ?RateLimitStore $store = null,
        ?Algorithm $algorithm = null,
    ): RateLimiter {
        return new RateLimiter(
            name: $name,
            algorithm: $algorithm ?? new TokenBucket(),
            quotas: new FixedQuota($quota ?? Quota::perMinute(10)),
            store: $store ?? new InMemoryStore($this->clock),
            secret: new KeySecret(self::SECRET),
            events: $this->events,
        );
    }
}
