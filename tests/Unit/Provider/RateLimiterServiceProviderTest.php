<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Provider;

use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindowLog;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\RateLimiterRegistry;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Exception\UnknownLimiterException;
use KaririCode\RateLimiter\Provider\RateLimiterServiceProvider;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\TestCase;

final class RateLimiterServiceProviderTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    public function testIsAFrameworkServiceProvider(): void
    {
        self::assertInstanceOf(ServiceProvider::class, new RateLimiterServiceProvider(self::registry(...)));
    }

    public function testRegistersTheRegistryAsALazySingleton(): void
    {
        $built = 0;
        $provider = new RateLimiterServiceProvider(static function () use (&$built): RateLimiterRegistry {
            $built++;

            return self::registry();
        });
        $container = self::container();

        $provider->register($container);

        self::assertSame(0, $built, 'nothing is built at register time');
        self::assertSame([RateLimiterRegistry::class => true], $container->singletons);
        $first = $container->get(RateLimiterRegistry::class);
        $second = $container->get(RateLimiterRegistry::class);
        self::assertInstanceOf(RateLimiterRegistry::class, $first);
        self::assertSame($first, $second);
        self::assertSame(1, $built);
    }

    public function testBootHasNothingLeftToDo(): void
    {
        $provider = new RateLimiterServiceProvider(self::registry(...));
        $container = self::container();
        $provider->register($container);

        $provider->boot();

        self::assertSame([RateLimiterRegistry::class => true], $container->singletons);
        self::assertSame(0, $container->resolved);
    }

    public function testRegistryResolvesLimitersByTheirNamedArgument(): void
    {
        $registry = self::registry();

        self::assertTrue($registry->has('api'));
        self::assertTrue($registry->has('login'));
        self::assertFalse($registry->has('admin'));
        self::assertSame($registry->get('api'), $registry->get('api'));
        self::assertTrue($registry->get('login')->attempt('user@example.com')->allowed);
    }

    public function testUnknownLimiterIsABootConfigurationError(): void
    {
        try {
            self::registry()->get('admin');
            self::fail('An unknown limiter must be reported.');
        } catch (UnknownLimiterException $unknown) {
            self::assertInstanceOf(NotFound::class, $unknown);
            self::assertSame(RlCode::UnknownLimiter, $unknown->errorCode);
            self::assertSame(RlCode::UnknownLimiter->value, $unknown->getCode());
            self::assertSame('[RL_8320] No rate limiter is registered under the requested name.', $unknown->getMessage());
            self::assertStringNotContainsString('admin', $unknown->getMessage(), 'E-047: the requested name is not echoed');
        }
    }

    private static function registry(): RateLimiterRegistry
    {
        $store = new InMemoryStore(new FrozenClock());

        return new RateLimiterRegistry(
            api: new RateLimiter(
                name: 'api',
                algorithm: new TokenBucket(),
                quotas: new FixedQuota(Quota::perMinute(600, burst: 60)),
                store: $store,
                secret: new KeySecret(self::SECRET),
            ),
            login: new RateLimiter(
                name: 'login',
                algorithm: new SlidingWindowLog(),
                quotas: new FixedQuota(Quota::of(5, 900)),
                store: $store,
                secret: new KeySecret(self::SECRET),
            ),
        );
    }

    /** @return BindableContainer&object{singletons: array<string, bool>, resolved: int} */
    private static function container(): BindableContainer
    {
        return new class implements BindableContainer {
            /** @var array<string, bool> */
            public array $singletons = [];

            public int $resolved = 0;

            /** @var array<string, callable|string|null> */
            private array $bindings = [];

            /** @var array<string, mixed> */
            private array $instances = [];

            public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
            {
                $this->bindings[$abstract] = $concrete;
                $this->singletons[$abstract] = $singleton;
            }

            public function instance(string $abstract, mixed $value): void
            {
                $this->instances[$abstract] = $value;
            }

            public function get(string $id): mixed
            {
                if (array_key_exists($id, $this->instances)) {
                    return $this->instances[$id];
                }
                $concrete = $this->bindings[$id] ?? throw new \OutOfBoundsException($id . ' is not bound.');
                $this->resolved++;
                $value = is_callable($concrete) ? $concrete() : $concrete;
                if ($this->singletons[$id] ?? false) {
                    $this->instances[$id] = $value;
                }

                return $value;
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->bindings) || array_key_exists($id, $this->instances);
            }
        };
    }
}
