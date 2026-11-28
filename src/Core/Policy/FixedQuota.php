<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Policy;

use KaririCode\RateLimiter\Contract\QuotaPolicy;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * The same quota for every key: the common case of one public limit per
 * endpoint or operation.
 *
 * Preconditions: none beyond a valid Quota.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `new FixedQuota(Quota::of(5, 900))` — 5 login attempts per 15 minutes.
 *
 * References: SPEC-001 §7.
 */
final readonly class FixedQuota implements QuotaPolicy
{
    public function __construct(private Quota $quota) {}

    #[\Override]
    public function quotaFor(string $key): Quota
    {
        return $this->quota;
    }
}
