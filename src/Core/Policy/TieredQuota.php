<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core\Policy;

use KaririCode\RateLimiter\Contract\QuotaPolicy;
use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\ValueObject\Quota;

/**
 * Plan-based quotas: $tierOf maps a key to its tier (the account's
 * subscription, for example), read on every call so an upgrade applies at
 * once.
 *
 * Preconditions: $fallback is one of the tiers and should be the most
 * restrictive, so a failed or unknown lookup never upgrades anyone.
 *
 * Thread-safety: immutable; $tierOf must be safe to call concurrently.
 *
 * Side effects: whatever $tierOf does (a cache or database read).
 *
 * Example: `new TieredQuota(tiers: ['free' => Quota::perHour(100), 'pro' => Quota::perHour(10_000)], tierOf: $plans->tierOf(...), fallback: 'free')`
 *
 * References: SPEC-001 §7.
 */
final readonly class TieredQuota implements QuotaPolicy
{
    /**
     * @param array<string, Quota>     $tiers
     * @param \Closure(string): string $tierOf
     *
     * @throws ConfigurationException 8333 when $fallback is not one of $tiers
     */
    public function __construct(
        private array $tiers,
        private \Closure $tierOf,
        private string $fallback,
    ) {
        if (!array_key_exists($fallback, $tiers)) {
            throw ConfigurationException::invalidTiers();
        }
    }

    #[\Override]
    public function quotaFor(string $key): Quota
    {
        return $this->tiers[($this->tierOf)($key)] ?? $this->tiers[$this->fallback];
    }
}
