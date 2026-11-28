<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Contract;

use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Chooses the quota that applies to a key at the moment of each call, so
 * plan changes and load adaptation take effect without a redeploy.
 *
 * Preconditions: receives the raw caller key, before it is digested;
 * implementations must not store or log it.
 *
 * Thread-safety: implementations should be stateless; RateLimiter calls them
 * on every attempt and peek.
 *
 * Side effects: none expected; a lookup such as the account's plan belongs
 * to the implementation.
 *
 * Example: `new FixedQuota(Quota::perMinute(600, burst: 60))`
 *
 * References: SPEC-001 §7.
 */
interface QuotaPolicy
{
    public function quotaFor(string $key): Quota;
}
