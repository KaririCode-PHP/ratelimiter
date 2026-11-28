<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Core\Algorithm;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Core\Algorithm\FixedWindow;
use KaririCode\RateLimiter\Core\Algorithm\Gcra;
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindow;
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindowLog;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Behaviour specific to each rule, including the 3.1 defects it must not repeat. */
final class AlgorithmEdgeCasesTest extends TestCase
{
    private const int T0 = 1_767_225_600_000;

    public function testTokenBucketRefillsProportionallyAndNeverAboveBurst(): void
    {
        $bucket = new TokenBucket();
        $quota = Quota::perMinute(60, burst: 10);
        $state = [];
        self::step($bucket, $quota, $state, 10, self::T0);

        self::assertSame(3, self::step($bucket, $quota, $state, 0, self::T0 + 3_000)->remaining);
        self::assertSame(10, self::step($bucket, $quota, $state, 0, self::T0 + 3_600_000)->remaining);
    }

    public function testTokenBucketKeyOutlivesARefillSlowerThanOneHour(): void
    {
        // 3.1 expired every bucket after 3600 s; a daily quota came back full after one hour.
        $bucket = new TokenBucket();
        $quota = Quota::perDay(24);
        $state = [];
        $write = self::step($bucket, $quota, $state, 24, self::T0);

        self::assertGreaterThanOrEqual(86_400_000, $write->resetAfterMs);
        self::assertGreaterThan(86_400_000, $write->ttlMs);
        self::assertSame(1, self::step($bucket, $quota, $state, 0, self::T0 + 3_600_000)->remaining);
    }

    public function testTokenBucketDoesNotRefillWhenTheClockMovesBackwards(): void
    {
        $bucket = new TokenBucket();
        $state = new AlgorithmState(['tokens' => 2.0, 'ts' => self::T0 + 5_000]);

        $evaluation = $bucket->evaluate($state, Quota::perMinute(60, burst: 10), 0, self::T0);

        self::assertSame(2, $evaluation->remaining);
    }

    public function testGcraWithBurstOneSpacesRequestsEvenly(): void
    {
        $gcra = new Gcra();
        $quota = Quota::perSecond(10, burst: 1);
        $state = [];

        self::assertTrue(self::step($gcra, $quota, $state, 1, self::T0)->allowed);
        $denied = self::step($gcra, $quota, $state, 1, self::T0);
        self::assertFalse($denied->allowed);
        self::assertSame(100, $denied->retryAfterMs);
        self::assertFalse(self::step($gcra, $quota, $state, 1, self::T0 + 99)->allowed);
        self::assertTrue(self::step($gcra, $quota, $state, 1, self::T0 + 100)->allowed);
    }

    public function testGcraAdmitsTheBurstBackToBackThenOnePerInterval(): void
    {
        $gcra = new Gcra();
        $quota = Quota::perMinute(60, burst: 5);
        $state = [];

        for ($i = 0; $i < 5; $i++) {
            self::assertTrue(self::step($gcra, $quota, $state, 1, self::T0)->allowed);
        }
        self::assertSame(1_000, self::step($gcra, $quota, $state, 1, self::T0)->retryAfterMs);
        self::assertSame(['tat'], array_keys($state), 'one number per key');
    }

    public function testFixedWindowAdmitsUpToTwiceTheLimitAcrossABoundary(): void
    {
        // Documented trade-off (README §4): cheap state, boundary bursts.
        $window = new FixedWindow();
        $quota = Quota::perMinute(5);
        $state = [];
        $admitted = 0;

        foreach ([self::T0 + 59_999, self::T0 + 60_000] as $at) {
            for ($i = 0; $i < 5; $i++) {
                $admitted += self::step($window, $quota, $state, 1, $at)->allowed ? 1 : 0;
            }
        }

        self::assertSame(10, $admitted);
    }

    public function testSlidingWindowWeighsThePreviousWindowByItsOverlap(): void
    {
        $window = new SlidingWindow();
        $quota = Quota::perMinute(10);
        $previous = intdiv(self::T0, 60_000) - 1;
        $state = ['window' => $previous, 'current' => 10.0, 'previous' => 0.0];
        $at = self::T0 + 15_000; // 45 s of the previous window still overlap: 10 × 0.75 = 7.5

        self::assertSame(2, self::step($window, $quota, $state, 0, $at)->remaining);
        self::assertTrue(self::step($window, $quota, $state, 1, $at)->allowed);
        self::assertTrue(self::step($window, $quota, $state, 1, $at)->allowed);

        $denied = self::step($window, $quota, $state, 1, $at);
        self::assertFalse($denied->allowed);
        self::assertSame(3_000, $denied->retryAfterMs, 'least wait until 10 × left/60 s + 2 + 1 <= 10');
        self::assertTrue(self::step($window, $quota, $state, 1, $at + 3_000)->allowed);
    }

    public function testSlidingWindowReportsZeroNotNegativeWhenAboveTheLimit(): void
    {
        // 3.1 returned a negative remaining here, and the result constructor threw.
        $window = new SlidingWindow();
        $shrunk = Quota::perMinute(5);
        $state = new AlgorithmState(['window' => intdiv(self::T0, 60_000), 'current' => 10.0, 'previous' => 8.0]);

        $evaluation = $window->evaluate($state, $shrunk, 1, self::T0 + 30_000);

        self::assertFalse($evaluation->allowed);
        self::assertSame(0, $evaluation->remaining);
        self::assertSame(0, $evaluation->result(5)->remaining);
    }

    public function testSlidingLogCountsExactlyOverTheTrailingPeriod(): void
    {
        $log = new SlidingWindowLog();
        $quota = Quota::perMinute(3);
        $state = [];

        foreach ([0, 20_000, 40_000] as $offset) {
            self::assertTrue(self::step($log, $quota, $state, 1, self::T0 + $offset)->allowed);
        }
        $denied = self::step($log, $quota, $state, 1, self::T0 + 59_999);
        self::assertFalse($denied->allowed);
        self::assertSame(1, $denied->retryAfterMs);
        self::assertTrue(self::step($log, $quota, $state, 1, self::T0 + 60_000)->allowed);
    }

    public function testSlidingLogRecordsOneEntryPerUnitEvenAtTheSameInstant(): void
    {
        $log = new SlidingWindowLog();
        $state = [];

        $evaluation = self::step($log, Quota::perMinute(10), $state, 3, self::T0);

        self::assertSame(7, $evaluation->remaining);
        self::assertSame([self::T0, self::T0, self::T0], $state['log'] ?? null);
    }

    #[Group('fail-closed')]
    public function testSlidingLogMembersCarryAFreshNoncePerRequest(): void
    {
        // 3.1 used "now:i" as the member: two requests in the same millisecond overwrote each other.
        $log = new SlidingWindowLog();
        $quota = Quota::perMinute(10);
        $first = $log->arguments($quota, 1)[3] ?? null;
        $second = $log->arguments($quota, 1)[3] ?? null;

        self::assertIsString($first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first);
        self::assertNotSame($first, $second);
        self::assertStringContainsString("nonce .. ':' .. i", $log->script());
    }

    /** @return iterable<string, array{Algorithm}> */
    public static function algorithms(): iterable
    {
        yield 'token bucket' => [new TokenBucket()];
        yield 'gcra' => [new Gcra()];
        yield 'fixed window' => [new FixedWindow()];
        yield 'sliding window' => [new SlidingWindow()];
        yield 'sliding log' => [new SlidingWindowLog()];
    }

    #[DataProvider('algorithms')]
    public function testMalformedStateReadsAsAFreshKey(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(5);
        $garbage = new AlgorithmState(['tokens' => [1, 2], 'ts' => [3], 'tat' => [4], 'window' => [5], 'count' => [6], 'current' => [7], 'previous' => [8], 'log' => 9]);

        $fromGarbage = $algorithm->evaluate($garbage, $quota, 1, self::T0);
        $fresh = $algorithm->evaluate(new AlgorithmState(), $quota, 1, self::T0);

        self::assertEquals($fresh, $fromGarbage);
    }

    #[DataProvider('algorithms')]
    public function testShrunkQuotaReportsWithinZeroAndTheNewCapacity(Algorithm $algorithm): void
    {
        // AdaptiveQuota can shrink a quota between two calls on the same key,
        // leaving more consumption on record than the new quota allows.
        $state = [];
        self::step($algorithm, Quota::perMinute(10), $state, 8, self::T0);

        $shrunk = Quota::perMinute(4, burst: 2);
        $capacity = $algorithm->capacity($shrunk);
        $evaluation = $algorithm->evaluate(new AlgorithmState($state), $shrunk, 0, self::T0);

        self::assertGreaterThanOrEqual(0, $evaluation->remaining);
        self::assertLessThanOrEqual($capacity, $evaluation->remaining);
        self::assertLessThanOrEqual($capacity, $evaluation->result($capacity)->remaining);
    }

    public function testPartiallyWrittenStateCountsMissingFieldsAsFresh(): void
    {
        $window = intdiv(self::T0, 60_000);
        $quota = Quota::perMinute(5);

        self::assertSame(5, (new FixedWindow())->evaluate(new AlgorithmState(['window' => $window]), $quota, 0, self::T0)->remaining);
        self::assertSame(5, (new FixedWindow())->evaluate(new AlgorithmState(['window' => $window, 'count' => [7]]), $quota, 0, self::T0)->remaining);
        self::assertSame(5, (new SlidingWindow())->evaluate(new AlgorithmState(['window' => $window]), $quota, 0, self::T0)->remaining);
        self::assertSame(5, (new TokenBucket())->evaluate(new AlgorithmState(['ts' => self::T0 - 1_000]), $quota, 0, self::T0)->remaining);
        self::assertSame(5, (new TokenBucket())->evaluate(new AlgorithmState(['tokens' => 1.0]), $quota, 0, self::T0)->remaining);
    }

    public function testTokenBucketRetryCountsThePartiallyRefilledToken(): void
    {
        $bucket = new TokenBucket();
        $quota = Quota::perMinute(7); // one token every 8571.43 ms
        $state = [];
        self::step($bucket, $quota, $state, 7, self::T0);

        $denied = self::step($bucket, $quota, $state, 1, self::T0 + 3_000); // 0.35 token back
        self::assertSame(5_572, $denied->retryAfterMs);
        self::assertTrue(self::step($bucket, $quota, $state, 1, self::T0 + 3_000 + 5_572)->allowed);
    }

    public function testSlidingWindowResetWaitsOnlyForThePreviousWindowWhenTheCurrentIsEmpty(): void
    {
        $window = new SlidingWindow();
        $state = new AlgorithmState(['window' => intdiv(self::T0, 60_000) - 1, 'current' => 5.0, 'previous' => 0.0]);

        $peek = $window->evaluate($state, Quota::perMinute(10), 0, self::T0 + 15_000);

        self::assertSame(45_000, $peek->resetAfterMs);
    }

    public function testSlidingWindowFullCurrentWindowWaitsIntoTheNextOne(): void
    {
        // estimate = 5 × 30/60 + 10 = 12.5; next window at +30 s holds 10 × left/60,
        // which leaves room for one unit once left <= 54 s, i.e. 36 s from now.
        $window = new SlidingWindow();
        $quota = Quota::perMinute(10);
        $state = ['window' => intdiv(self::T0, 60_000), 'current' => 10.0, 'previous' => 5.0];
        $at = self::T0 + 30_000;

        $denied = self::step($window, $quota, $state, 1, $at);

        self::assertSame(36_000, $denied->retryAfterMs);
        self::assertTrue(self::step($window, $quota, $state, 1, $at + 36_000)->allowed);
    }

    public function testSlidingWindowRetryRoundsUp(): void
    {
        $window = new SlidingWindow();
        $quota = Quota::perMinute(10);
        $state = ['window' => intdiv(self::T0, 60_000) - 1, 'current' => 7.0, 'previous' => 0.0];
        $at = self::T0 + 15_000; // 7 × 0.75 = 5.25 carried over

        self::assertTrue(self::step($window, $quota, $state, 4, $at)->allowed);
        $denied = self::step($window, $quota, $state, 1, $at);

        self::assertSame(2_143, $denied->retryAfterMs, '45000 − 5 × 60000 / 7 = 2142.86');
        self::assertTrue(self::step($window, $quota, $state, 1, $at + 2_143)->allowed);
    }

    public function testSlidingLogLargerCostsWaitForOlderEntriesInOrder(): void
    {
        $log = new SlidingWindowLog();
        $quota = Quota::perMinute(5);
        $unsorted = ['log' => [self::T0 - 10_000, self::T0 - 50_000, self::T0 - 30_000, self::T0 - 20_000, self::T0 - 40_000]];

        self::assertSame(10_000, $log->evaluate(new AlgorithmState($unsorted), $quota, 1, self::T0)->retryAfterMs);
        self::assertSame(20_000, $log->evaluate(new AlgorithmState($unsorted), $quota, 2, self::T0)->retryAfterMs);
        self::assertSame(50_000, $log->evaluate(new AlgorithmState($unsorted), $quota, 5, self::T0)->retryAfterMs);
    }

    /** @param array<string, int|float|list<int>> $state */
    private static function step(Algorithm $algorithm, Quota $quota, array &$state, int $cost, int $nowMs): Evaluation
    {
        $evaluation = $algorithm->evaluate(new AlgorithmState($state), $quota, $cost, $nowMs);
        if ($cost > 0 && $evaluation->allowed) {
            $state = $evaluation->state;
        }

        return $evaluation;
    }
}
