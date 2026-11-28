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
use PHPUnit\Framework\TestCase;

/**
 * The Algorithm contract (ADR-001) checked on all five rules through their
 * PHP reference executor. RedisStoreTest checks that the Lua executor gives
 * the same answers.
 */
final class AlgorithmContractTest extends TestCase
{
    /** 2026-01-01T00:00:00Z: aligned to second, minute, hour and day windows. */
    private const int T0 = 1_767_225_600_000;

    /** @return iterable<string, array{Algorithm}> */
    public static function algorithms(): iterable
    {
        yield 'token bucket' => [new TokenBucket()];
        yield 'gcra' => [new Gcra()];
        yield 'fixed window' => [new FixedWindow()];
        yield 'sliding window' => [new SlidingWindow()];
        yield 'sliding log' => [new SlidingWindowLog()];
    }

    public function testNamesArePinnedBecauseTheyArePartOfTheStorageKey(): void
    {
        $names = array_map(
            static fn(array $case): string => $case[0]->name(),
            iterator_to_array(self::algorithms()),
        );

        self::assertSame(
            ['token_bucket', 'gcra', 'fixed_window', 'sliding_window', 'sliding_log'],
            array_values($names),
        );
    }

    public function testBucketsAreSizedByBurstAndWindowsByLimit(): void
    {
        $quota = Quota::perMinute(10, burst: 3);

        self::assertSame(3, (new TokenBucket())->capacity($quota));
        self::assertSame(3, (new Gcra())->capacity($quota));
        self::assertSame(10, (new FixedWindow())->capacity($quota));
        self::assertSame(10, (new SlidingWindow())->capacity($quota));
        self::assertSame(10, (new SlidingWindowLog())->capacity($quota));
    }

    #[DataProvider('algorithms')]
    public function testScriptReadsRedisTimeTouchesOnlyKeys1AndUsesEveryArgument(Algorithm $algorithm): void
    {
        $script = $algorithm->script();
        $arguments = $algorithm->arguments(Quota::perMinute(5), 1);

        self::assertStringContainsString("redis.call('TIME')", $script);
        self::assertSame(1, preg_match_all('/redis\.call\(\'TIME\'\)/', $script));
        preg_match_all('/redis\.call\(\'([A-Z]+)\'\s*,\s*([^,)]+)/', $script, $calls, PREG_SET_ORDER);
        self::assertNotEmpty($calls);
        foreach ($calls as [, $command, $target]) {
            self::assertSame('KEYS[1]', trim($target), $command . ' must only touch KEYS[1]');
        }
        preg_match_all('/KEYS\[(\d+)\]/', $script, $keys);
        self::assertSame(['1'], array_values(array_unique($keys[1])));

        preg_match_all('/ARGV\[(\d+)\]/', $script, $argv);
        $indexes = array_values(array_unique(array_map(intval(...), $argv[1])));
        sort($indexes);
        self::assertSame(range(1, count($arguments)), $indexes, 'the script reads every argument, and only those');
    }

    #[DataProvider('algorithms')]
    public function testFreshKeyAdmitsExactlyItsCapacityAtOneInstant(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(5);
        $state = [];
        $admitted = 0;

        for ($i = 0; $i < 10; $i++) {
            $admitted += self::step($algorithm, $quota, $state, 1, self::T0)->allowed ? 1 : 0;
        }

        self::assertSame(5, $admitted);
    }

    #[DataProvider('algorithms')]
    public function testPeekAnswersForOneUnitAndNeverConsumes(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(5);
        $state = [];

        $fresh = self::step($algorithm, $quota, $state, 0, self::T0);
        self::assertTrue($fresh->allowed);
        self::assertSame(5, $fresh->remaining);
        self::assertSame(0, $fresh->resetAfterMs);
        self::assertSame([], $state, 'a peek persists nothing');

        self::step($algorithm, $quota, $state, 4, self::T0);
        $oneLeft = self::step($algorithm, $quota, $state, 0, self::T0);
        self::assertTrue($oneLeft->allowed);
        self::assertSame(1, $oneLeft->remaining);
        self::assertTrue(self::step($algorithm, $quota, $state, 0, self::T0)->allowed, 'peeking twice changes nothing');

        self::assertTrue(self::step($algorithm, $quota, $state, 1, self::T0)->allowed);
        $empty = self::step($algorithm, $quota, $state, 0, self::T0);
        self::assertFalse($empty->allowed);
        self::assertSame(0, $empty->remaining);
        self::assertGreaterThan(0, $empty->retryAfterMs);
    }

    #[DataProvider('algorithms')]
    public function testDenialNeverConsumesPartially(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(5);
        $state = [];
        self::step($algorithm, $quota, $state, 3, self::T0);

        $denied = self::step($algorithm, $quota, $state, 3, self::T0);
        self::assertFalse($denied->allowed);
        self::assertSame(2, $denied->remaining);

        $fits = self::step($algorithm, $quota, $state, 2, self::T0);
        self::assertTrue($fits->allowed);
        self::assertSame(0, $fits->remaining);
    }

    #[DataProvider('algorithms')]
    public function testRetryAfterIsSufficientAndOverestimatesByAtMostOneMillisecond(Algorithm $algorithm): void
    {
        // 7 per minute: one unit every 8571.43 ms, so rounding direction matters.
        $quota = Quota::perMinute(7);
        $state = [];
        self::step($algorithm, $quota, $state, 7, self::T0);

        $denied = self::step($algorithm, $quota, $state, 1, self::T0);
        self::assertFalse($denied->allowed);
        $retry = $denied->retryAfterMs;
        self::assertGreaterThan(1, $retry);

        $probe = $state;
        self::assertTrue(self::step($algorithm, $quota, $probe, 1, self::T0 + $retry)->allowed, 'waiting retryAfter is enough');
        $probe = $state;
        self::assertFalse(self::step($algorithm, $quota, $probe, 1, self::T0 + $retry - 2)->allowed, 'retryAfter is not padded');
    }

    #[DataProvider('algorithms')]
    public function testResetAfterIsWhenTheFullQuotaIsBack(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(7);
        $state = [];
        $consumed = self::step($algorithm, $quota, $state, 3, self::T0);
        $reset = $consumed->resetAfterMs;
        self::assertGreaterThan(0, $reset);

        $before = self::step($algorithm, $quota, $state, 0, self::T0 + $reset - 1);
        self::assertLessThan(7, $before->remaining);

        $after = self::step($algorithm, $quota, $state, 0, self::T0 + $reset);
        self::assertSame(7, $after->remaining);
        self::assertSame(0, $after->resetAfterMs);
    }

    #[DataProvider('algorithms')]
    public function testKeyExpiresOneSecondAfterItsQuotaIsBack(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(7);
        $state = [];

        foreach ([[1_234, 3], [5_000, 1], [61_000, 2]] as [$offset, $cost]) {
            $write = self::step($algorithm, $quota, $state, $cost, self::T0 + $offset);
            self::assertTrue($write->allowed);
            self::assertSame($write->resetAfterMs + 1_000, $write->ttlMs);
        }
    }

    #[DataProvider('algorithms')]
    public function testExpiredStateIsIndistinguishableFromAFreshKey(Algorithm $algorithm): void
    {
        $quota = Quota::perMinute(5);
        $state = [];
        $write = self::step($algorithm, $quota, $state, 4, self::T0 + 1_234);
        self::assertGreaterThan($write->resetAfterMs, $write->ttlMs, 'the key outlives its reset');

        foreach ([0, 1, 59_999, 3_600_000] as $later) {
            $at = self::T0 + 1_234 + $write->ttlMs + $later;
            $kept = $algorithm->evaluate(new AlgorithmState($state), $quota, 1, $at);
            $expired = $algorithm->evaluate(new AlgorithmState(), $quota, 1, $at);

            self::assertSame(
                [$expired->allowed, $expired->remaining, $expired->retryAfterMs, $expired->resetAfterMs],
                [$kept->allowed, $kept->remaining, $kept->retryAfterMs, $kept->resetAfterMs],
                'expiry must neither grant nor withhold capacity',
            );
        }
    }

    /** @return iterable<string, array{Algorithm, int, int}> */
    public static function randomTraffic(): iterable
    {
        // Admission bound over any period-long interval: burst + limit for
        // the buckets, two aligned windows for the window counters, the limit
        // itself for the exact log. Quota: 10 per minute, burst 4.
        $bounds = ['token bucket' => 14, 'gcra' => 14, 'fixed window' => 20, 'sliding window' => 20, 'sliding log' => 10];
        foreach (self::algorithms() as $label => [$algorithm]) {
            foreach ([7, 42, 2026] as $seed) {
                yield $label . ' seed ' . $seed => [$algorithm, $bounds[$label], $seed];
            }
        }
    }

    /** Property check (Spec V4.3.3 §19 testing standard) over seeded random traffic. */
    #[DataProvider('randomTraffic')]
    public function testInvariantsHoldUnderRandomTraffic(Algorithm $algorithm, int $bound, int $seed): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $quota = Quota::perMinute(10, burst: 4);
        $capacity = $algorithm->capacity($quota);
        $state = [];
        $now = self::T0;
        /** @var list<array{int, int}> $admitted */
        $admitted = [];

        for ($i = 0; $i < 400; $i++) {
            $now += $random->getInt(0, 3) === 0 ? 0 : $random->getInt(1, 20_000);
            $cost = $random->getInt(0, $capacity);
            $peek = $algorithm->evaluate(new AlgorithmState($state), $quota, 0, $now);
            $evaluation = self::step($algorithm, $quota, $state, $cost, $now);

            self::assertGreaterThanOrEqual(0, $evaluation->remaining);
            self::assertLessThanOrEqual($capacity, $evaluation->remaining);
            self::assertGreaterThanOrEqual(0, $evaluation->resetAfterMs);
            self::assertGreaterThan($evaluation->resetAfterMs, $evaluation->ttlMs);
            if ($cost <= 1) {
                self::assertSame($peek->allowed, $evaluation->allowed, 'peek predicts a one-unit attempt');
            }
            if ($evaluation->allowed) {
                self::assertSame(0, $evaluation->retryAfterMs);
            } else {
                $retry = $evaluation->retryAfterMs;
                self::assertGreaterThan(0, $retry);
                $probe = $state;
                self::assertTrue(self::step($algorithm, $quota, $probe, max($cost, 1), $now + $retry)->allowed, 'retryAfter is enough');
                if ($retry >= 2) {
                    $probe = $state;
                    self::assertFalse(self::step($algorithm, $quota, $probe, max($cost, 1), $now + $retry - 2)->allowed, 'retryAfter is tight');
                }
            }
            if ($evaluation->allowed && $cost > 0) {
                self::assertSame($evaluation->resetAfterMs + 1_000, $evaluation->ttlMs);
                $admitted[] = [$now, $cost];
            }
        }

        foreach ($admitted as [$from]) {
            $inPeriod = array_sum(array_map(
                static fn(array $admission): int => $admission[0] >= $from && $admission[0] < $from + $quota->periodMs ? $admission[1] : 0,
                $admitted,
            ));
            self::assertLessThanOrEqual($bound, $inPeriod, sprintf('admitted in the period starting at +%d ms', $from - self::T0));
        }
    }

    /**
     * One request handled the way every store must: state is persisted only
     * when units were consumed.
     *
     * @param array<string, int|float|list<int>> $state
     */
    private static function step(Algorithm $algorithm, Quota $quota, array &$state, int $cost, int $nowMs): Evaluation
    {
        $evaluation = $algorithm->evaluate(new AlgorithmState($state), $quota, $cost, $nowMs);
        if ($cost > 0 && $evaluation->allowed) {
            $state = $evaluation->state;
        }

        return $evaluation;
    }
}
