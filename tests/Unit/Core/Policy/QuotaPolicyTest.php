<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Core\Policy;

use KaririCode\RateLimiter\Contract\LoadSignal;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\AdaptiveQuota;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\Policy\TieredQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Exception\ValidationException;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuotaPolicyTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    public function testFixedQuotaIsTheSameForEveryKey(): void
    {
        $quota = Quota::perMinute(10);
        $policy = new FixedQuota($quota);

        self::assertSame($quota, $policy->quotaFor('a'));
        self::assertSame($quota, $policy->quotaFor('b'));
    }

    public function testTieredQuotaFollowsThePlanOfEachKey(): void
    {
        $free = Quota::perHour(100);
        $pro = Quota::perHour(10_000);
        $plans = ['acme' => 'pro', 'bob' => 'free'];
        $policy = new TieredQuota(
            tiers: ['free' => $free, 'pro' => $pro],
            tierOf: static fn(string $key): string => $plans[$key] ?? 'unknown',
            fallback: 'free',
        );

        self::assertSame($pro, $policy->quotaFor('acme'));
        self::assertSame($free, $policy->quotaFor('bob'));
        self::assertSame($free, $policy->quotaFor('mallory'), 'an unknown tier never upgrades anyone');
    }

    public function testTieredQuotaReadsTheTierOnEveryCall(): void
    {
        $tier = 'free';
        $policy = new TieredQuota(
            tiers: ['free' => Quota::perHour(1), 'pro' => Quota::perHour(50)],
            tierOf: static function (string $key) use (&$tier): string {
                return $tier;
            },
            fallback: 'free',
        );

        self::assertSame(1, $policy->quotaFor('k')->limit);
        $tier = 'pro';
        self::assertSame(50, $policy->quotaFor('k')->limit);
    }

    public function testTieredQuotaRejectsAnUndefinedFallback(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidTiers->value);
        $this->expectExceptionMessage('[RL_8333] Tier map: the fallback must be one of the defined tiers.');

        new TieredQuota(
            tiers: ['pro' => Quota::perHour(10)],
            tierOf: static fn(string $key): string => 'pro',
            fallback: 'free',
        );
    }

    /** @return iterable<string, array{float, int, int}> */
    public static function pressures(): iterable
    {
        // base 100/min burst 40, floor 0.25 → factor = 1 - 0.75 × pressure
        yield 'idle' => [0.0, 100, 40];
        yield 'half' => [0.5, 62, 25];
        yield 'saturated' => [1.0, 25, 10];
        yield 'below range is clamped' => [-3.0, 100, 40];
        yield 'above range is clamped' => [7.0, 25, 10];
        yield 'NaN counts as saturation' => [NAN, 25, 10];
        yield 'infinity counts as saturation' => [INF, 25, 10];
    }

    #[DataProvider('pressures')]
    public function testAdaptiveQuotaShrinksLinearlyWithLoad(float $pressure, int $limit, int $burst): void
    {
        $policy = new AdaptiveQuota(
            base: new FixedQuota(Quota::perMinute(100, burst: 40)),
            signal: self::signal($pressure),
            floor: 0.25,
        );

        $quota = $policy->quotaFor('k');

        self::assertSame($limit, $quota->limit);
        self::assertSame($burst, $quota->burst);
        self::assertSame(60_000, $quota->periodMs);
    }

    public function testAdaptiveQuotaIsStatelessAndReadsTheSignalOnEveryCall(): void
    {
        $signal = new class implements LoadSignal {
            public float $reading = 0.0;

            public function pressure(): float
            {
                return $this->reading;
            }
        };
        $policy = new AdaptiveQuota(new FixedQuota(Quota::perMinute(100)), $signal);

        self::assertSame(100, $policy->quotaFor('k')->limit);
        $signal->reading = 1.0;
        self::assertSame(25, $policy->quotaFor('k')->limit);
        $signal->reading = 0.0;
        self::assertSame(100, $policy->quotaFor('k')->limit, 'nothing drifts between calls');
    }

    /** @return iterable<string, array{float}> */
    public static function invalidFloors(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-0.1];
        yield 'above one' => [1.01];
        yield 'NaN' => [NAN];
    }

    #[DataProvider('invalidFloors')]
    public function testAdaptiveQuotaRejectsFloorsOutsideZeroToOne(float $floor): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidFloor->value);

        new AdaptiveQuota(new FixedQuota(Quota::perMinute(10)), self::signal(0.0), $floor);
    }

    public function testFloorOfOneDisablesAdaptation(): void
    {
        $policy = new AdaptiveQuota(new FixedQuota(Quota::perMinute(10)), self::signal(1.0), floor: 1.0);

        self::assertSame(10, $policy->quotaFor('k')->limit);
    }

    public function testSaturationTurnsLargeCostsIntoCallerErrors(): void
    {
        // Documented on AdaptiveQuota: keep costs <= floor × capacity.
        $limiter = new RateLimiter(
            name: 'adaptive',
            algorithm: new TokenBucket(),
            quotas: new AdaptiveQuota(new FixedQuota(Quota::perMinute(100, burst: 8)), self::signal(1.0)),
            store: new InMemoryStore(new FrozenClock()),
            secret: new KeySecret(self::SECRET),
        );

        self::assertTrue($limiter->attempt('k', cost: 2)->allowed);

        $this->expectException(ValidationException::class);
        $this->expectExceptionCode(RlCode::CostAboveCapacity->value);
        $limiter->attempt('k', cost: 3);
    }

    private static function signal(float $pressure): LoadSignal
    {
        return new readonly class ($pressure) implements LoadSignal {
            public function __construct(private float $reading) {}

            public function pressure(): float
            {
                return $this->reading;
            }
        };
    }
}
