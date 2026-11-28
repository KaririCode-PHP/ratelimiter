<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

use KaririCode\Exception\NotFoundException;

/**
 * Lookup of a limiter name that was never registered: a boot configuration
 * error. Callers that may ask for an absent name check has() first.
 *
 *     8320  notRegistered  RateLimiterRegistry::get() of an unregistered name
 *
 * Preconditions: the message does not repeat the requested name (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `$registry->get('admin')` without an `admin` limiter throws 8320.
 *
 * References: kariricode/exception NotFoundException (the contract's NotFound
 * family); Spec V4.3.3 E-036 and E-047; ADR-009.
 */
final class UnknownLimiterException extends NotFoundException
{
    private function __construct()
    {
        parent::__construct(
            errorCode: RlCode::UnknownLimiter,
            message: 'No rate limiter is registered under the requested name.',
        );
    }

    public static function notRegistered(): self
    {
        return new self();
    }
}
