<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\ValueObject;

use KaririCode\RateLimiter\Exception\ConfigurationException;

/**
 * Admission budget: $limit units per period, with bursts of up to $burst
 * units for the bucket algorithms (the window algorithms cap at $limit).
 *
 * Preconditions: every value is at least 1; the period is given in whole
 * seconds and kept in milliseconds.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `Quota::perMinute(600, burst: 60)` — 10 per second on average, at most 60 at once.
 *
 * References: SPEC-001 §2 and §7.
 */
final readonly class Quota
{
    private function __construct(
        public int $limit,
        public int $periodMs,
        public int $burst,
    ) {}

    /** @throws ConfigurationException 8330 when a value is below 1 */
    public static function of(int $limit, int $periodSeconds, ?int $burst = null): self
    {
        $burst ??= $limit;

        return match (true) {
            $limit < 1 => throw ConfigurationException::invalidQuota('limit'),
            $periodSeconds < 1 => throw ConfigurationException::invalidQuota('period'),
            $burst < 1 => throw ConfigurationException::invalidQuota('burst'),
            default => new self(limit: $limit, periodMs: $periodSeconds * 1_000, burst: $burst),
        };
    }

    public static function perSecond(int $limit, ?int $burst = null): self
    {
        return self::of(limit: $limit, periodSeconds: 1, burst: $burst);
    }

    public static function perMinute(int $limit, ?int $burst = null): self
    {
        return self::of(limit: $limit, periodSeconds: 60, burst: $burst);
    }

    public static function perHour(int $limit, ?int $burst = null): self
    {
        return self::of(limit: $limit, periodSeconds: 3_600, burst: $burst);
    }

    public static function perDay(int $limit, ?int $burst = null): self
    {
        return self::of(limit: $limit, periodSeconds: 86_400, burst: $burst);
    }

    /**
     * Same period; limit and burst multiplied by $factor, floored, never below 1.
     *
     * @throws ConfigurationException 8331 when $factor is not a finite number above 0
     */
    public function scaled(float $factor): self
    {
        if (!is_finite($factor) || $factor <= 0.0) {
            throw ConfigurationException::invalidScaleFactor();
        }

        return new self(
            limit: max(1, (int) floor((float) $this->limit * $factor)),
            periodMs: $this->periodMs,
            burst: max(1, (int) floor((float) $this->burst * $factor)),
        );
    }

    public function periodSeconds(): int
    {
        return intdiv($this->periodMs, 1_000);
    }
}
