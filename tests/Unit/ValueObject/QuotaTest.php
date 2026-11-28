<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\ValueObject;

use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuotaTest extends TestCase
{
    public function testNamedConstructorsNormaliseToMilliseconds(): void
    {
        $quota = Quota::perMinute(10);

        self::assertSame(10, $quota->limit);
        self::assertSame(60_000, $quota->periodMs);
        self::assertSame(10, $quota->burst);
        self::assertSame(60, $quota->periodSeconds());
        self::assertSame(3, Quota::perSecond(5, burst: 3)->burst);
        self::assertSame(86_400_000, Quota::perDay(1)->periodMs);
    }

    /** @return iterable<string, array{int, int, ?int}> */
    public static function invalidQuotas(): iterable
    {
        yield 'zero limit' => [0, 60, null];
        yield 'zero period' => [10, 0, null];
        yield 'zero burst' => [10, 60, 0];
    }

    #[DataProvider('invalidQuotas')]
    public function testRejectsNonPositiveValues(int $limit, int $periodSeconds, ?int $burst): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidQuota->value);

        Quota::of(limit: $limit, periodSeconds: $periodSeconds, burst: $burst);
    }

    public function testScalingFloorsAndNeverDropsBelowOne(): void
    {
        $scaled = Quota::perMinute(10, burst: 4)->scaled(0.25);

        self::assertSame(2, $scaled->limit);
        self::assertSame(1, $scaled->burst);
        self::assertSame(60_000, $scaled->periodMs);
        self::assertSame(1, Quota::perMinute(3)->scaled(0.01)->limit);
    }

    public function testEveryNamedPeriodIsExact(): void
    {
        self::assertSame(1_000, Quota::perSecond(1)->periodMs);
        self::assertSame(3_600_000, Quota::perHour(1)->periodMs);
        self::assertSame(86_400, Quota::perDay(1)->periodSeconds());
        self::assertSame(900, Quota::of(5, 900)->periodSeconds());
    }

    public function testRejectionNamesTheOffendingField(): void
    {
        $this->expectExceptionMessage('[RL_8330] Quota limit must be at least 1.');

        Quota::of(limit: 0, periodSeconds: 60, burst: 5);
    }

    public function testScalingFloorsTheBurstToo(): void
    {
        $scaled = Quota::perMinute(10, burst: 5)->scaled(0.5);

        self::assertSame(5, $scaled->limit);
        self::assertSame(2, $scaled->burst);
        self::assertSame(1, Quota::perMinute(3, burst: 3)->scaled(0.01)->burst);
    }

    public function testScalingRejectsZero(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(RlCode::InvalidScaleFactor->value);

        Quota::perMinute(10)->scaled(0.0);
    }

    public function testScalingRejectsNonFiniteFactors(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('[RL_8331] Quota scale factor must be a finite number above 0.');

        Quota::perMinute(10)->scaled(NAN);
    }
}
