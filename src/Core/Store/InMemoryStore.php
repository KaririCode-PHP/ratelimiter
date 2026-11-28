<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Store;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Contract\RateLimitStore;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;
use Psr\Clock\ClockInterface;

/**
 * Runs each algorithm's PHP reference over process memory: exact and, under a
 * frozen clock, deterministic, for tests, CLI tools and single-process
 * workers. Not shared between processes: under PHP-FPM every request would
 * start with a full quota.
 *
 * Preconditions: stores only admitted consumption. Expired entries are swept
 * whenever the map doubles since the previous sweep, so memory stays within
 * about twice the keys written during one TTL (at least 1024 entries), at
 * amortised O(1) cost per write.
 *
 * Thread-safety: mutable and per process; not safe to share across threads.
 * Within one PHP process no I/O happens inside evaluate(), so coroutines do
 * not interleave in it.
 *
 * Side effects: mutates its own map.
 *
 * Example: `new InMemoryStore(new SystemClock())`, or a frozen PSR-20 clock in tests.
 *
 * References: SPEC-001 §5.3; ADR-001.
 */
final class InMemoryStore implements RateLimitStore, \Countable
{
    private const int SWEEP_FLOOR = 1_024;

    /** @var array<string, array{state: array<string, int|float|list<int>>, expiresAtMs: int}> */
    private array $entries = [];

    private int $sweepAt = self::SWEEP_FLOOR;

    public function __construct(private readonly ClockInterface $clock) {}

    #[\Override]
    public function evaluate(string $key, Algorithm $algorithm, Quota $quota, int $cost): RateLimitResult
    {
        $now = (int) $this->clock->now()->format('Uv');
        $entry = $this->entries[$key] ?? null;
        $state = $entry !== null && $entry['expiresAtMs'] > $now ? $entry['state'] : [];

        $evaluation = $algorithm->evaluate(state: new AlgorithmState($state), quota: $quota, cost: $cost, nowMs: $now);
        if ($cost > 0 && $evaluation->allowed) {
            $this->entries[$key] = ['state' => $evaluation->state, 'expiresAtMs' => $now + $evaluation->ttlMs];
            $this->evictExpired($now);
        }

        return $evaluation->result($algorithm->capacity($quota));
    }

    #[\Override]
    public function clear(string $key): void
    {
        unset($this->entries[$key]);
    }

    /** Keys held in memory, including expired ones not yet evicted. */
    #[\Override]
    public function count(): int
    {
        return count($this->entries);
    }

    private function evictExpired(int $now): void
    {
        if (count($this->entries) < $this->sweepAt) {
            return;
        }

        $this->entries = array_filter($this->entries, static fn(array $entry): bool => $entry['expiresAtMs'] > $now);
        $this->sweepAt = max(self::SWEEP_FLOOR, 2 * count($this->entries));
    }
}
