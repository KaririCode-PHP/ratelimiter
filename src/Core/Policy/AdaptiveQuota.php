<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Policy;

use KaririCode\RateLimiter\Contract\LoadSignal;
use KaririCode\RateLimiter\Contract\QuotaPolicy;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Shrinks the base quota linearly with load, down to $floor × base at full
 * saturation (ARFA P3, level 2). It reads the signal on every call and keeps
 * nothing, so no process drifts or resets.
 *
 * Preconditions: $floor is above 0 and at most 1. Keep request costs at or
 * below floor × capacity, or a saturated period rejects them as above
 * capacity (8301).
 *
 * Thread-safety: immutable; the signal must be safe to read concurrently.
 *
 * Side effects: reads the LoadSignal.
 *
 * Example: `new AdaptiveQuota(base: new FixedQuota(Quota::perMinute(600)), signal: $pressure, floor: 0.25)`
 *
 * References: ARFA 1.3 P3; SPEC-001 §7.
 */
final readonly class AdaptiveQuota implements QuotaPolicy
{
    /** @throws ConfigurationException 8335 when $floor is not above 0 and at most 1 */
    public function __construct(
        private QuotaPolicy $base,
        private LoadSignal $signal,
        private float $floor = 0.25,
    ) {
        if (!is_finite($floor) || $floor <= 0.0 || $floor > 1.0) {
            throw ConfigurationException::invalidFloor();
        }
    }

    #[\Override]
    public function quotaFor(string $key): Quota
    {
        $reading = $this->signal->pressure();
        $pressure = is_finite($reading) ? min(1.0, max(0.0, $reading)) : 1.0;

        return $this->base->quotaFor($key)->scaled(1.0 - (1.0 - $this->floor) * $pressure);
    }
}
