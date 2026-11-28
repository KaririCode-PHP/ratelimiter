<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * A limiter, quota, policy, secret or HTTP adapter was set up with values it
 * cannot work with; detected at construction, so a misconfigured limiter
 * never reaches production traffic.
 *
 *     8330  invalidQuota        Quota with a limit, period or burst below 1
 *     8331  invalidScaleFactor  Quota::scaled() with a factor that is not finite and above 0
 *     8332  invalidName         limiter or header policy name outside [a-z0-9][a-z0-9_-]{0,63}
 *     8333  invalidTiers        TieredQuota whose fallback is not a defined tier
 *     8334  weakSecret          KeySecret shorter than 32 bytes
 *     8335  invalidFloor        AdaptiveQuota floor outside (0, 1]
 *     8336  invalidWindow       RateLimitHeaders window below 1 second
 *     8337  invalidCostSetting  RateLimitMiddleware cost below 1
 *
 * Preconditions: operators fix it, callers cannot. Messages name the setting
 * and the rule, never the rejected value (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `new KeySecret('short')` throws 8334: "[RL_8334] Key secret must be at least 32 bytes."
 *
 * References: kariricode/exception ConfigurationException (the contract's
 * Configuration family); Spec V4.3.3 §8.4 and E-047; ADR-007; ADR-009.
 */
final class ConfigurationException extends ConfigurationFailure
{
    private function __construct(RlCode $code, string $message)
    {
        parent::__construct(errorCode: $code, message: $message);
    }

    /** @param 'limit'|'period'|'burst' $field */
    public static function invalidQuota(string $field): self
    {
        return new self(RlCode::InvalidQuota, sprintf('Quota %s must be at least 1.', $field));
    }

    public static function invalidScaleFactor(): self
    {
        return new self(RlCode::InvalidScaleFactor, 'Quota scale factor must be a finite number above 0.');
    }

    /** @param 'limiter name'|'header policy name' $subject */
    public static function invalidName(string $subject): self
    {
        return new self(
            RlCode::InvalidName,
            sprintf('Invalid %s: use 1 to 64 characters from [a-z0-9_-], starting with a letter or digit.', $subject),
        );
    }

    public static function invalidTiers(): self
    {
        return new self(RlCode::InvalidTiers, 'Tier map: the fallback must be one of the defined tiers.');
    }

    public static function weakSecret(int $minimumBytes): self
    {
        return new self(RlCode::WeakSecret, sprintf('Key secret must be at least %d bytes.', $minimumBytes));
    }

    public static function invalidFloor(): self
    {
        return new self(RlCode::InvalidFloor, 'Adaptive quota floor must be above 0 and at most 1.');
    }

    public static function invalidWindow(): self
    {
        return new self(RlCode::InvalidWindow, 'Rate-limit window must be at least 1 second.');
    }

    public static function invalidCostSetting(): self
    {
        return new self(RlCode::InvalidCostSetting, 'Middleware cost must be at least 1.');
    }
}
