<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

use KaririCode\Contract\Exception\Validation;

/**
 * The caller asked for something no amount of waiting can admit, or built a
 * decision that cannot exist; only changing the call resolves it.
 *
 *     8300  invalidCost        attempt() with a cost below 1
 *     8301  costAboveCapacity  a cost above the limiter's capacity (pair: RateLimiter::capacityFor())
 *     8302  invalidDecision    RateLimitResult values outside its invariants
 *
 * Preconditions: messages state the broken rule and never repeat the rejected
 * value (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `$limiter->attempt('k', cost: 0)` throws 8300: "[RL_8300] Cost must be at least 1."
 *
 * References: kariricode/contract 2.11.0 (Exception\Validation); Spec V4.3.3 §8.4, E-034 and E-047; ADR-007.
 */
final class ValidationException extends RateLimiterException implements Validation
{
    public const int INVALID_COST = 8300;

    public const int COST_ABOVE_CAPACITY = 8301;

    public const int INVALID_DECISION = 8302;

    private function __construct(int $code, string $text)
    {
        parent::__construct(message: self::tagged($code, $text), code: $code);
    }

    public static function invalidCost(): self
    {
        return new self(self::INVALID_COST, 'Cost must be at least 1.');
    }

    public static function costAboveCapacity(): self
    {
        return new self(self::COST_ABOVE_CAPACITY, "Cost exceeds the limiter's capacity, so it can never be admitted.");
    }

    public static function invalidDecision(): self
    {
        return new self(self::INVALID_DECISION, 'A decision needs limit >= 1, 0 <= remaining <= limit and a reset time >= 0.');
    }
}
