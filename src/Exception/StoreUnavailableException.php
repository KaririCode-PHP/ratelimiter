<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * The store could not produce an answer. RateLimiter turns it into a decision
 * through its FailureMode, so it escapes only from reset(), where pretending
 * the quota was restored would be a silent lie.
 *
 *     8310  unreachable      connection error or timeout (previous: the RedisException)
 *     8311  commandRejected  Redis answered with an error reply
 *     8312  malformedReply   the script reply was not four integers
 *
 * Preconditions: commandRejected() keeps only the error class Redis puts first
 * (WRONGTYPE, OOM, READONLY...); the rest of a Redis error can name keys or
 * hosts (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `$limiter->reset($key)` with Redis down throws 8310: "[RL_8310] Rate-limit store is unreachable."
 *
 * References: kariricode/contract 2.11.0 (Exception\Runtime; Resilience\RateLimiter::reset()); ADR-002; ADR-003.
 */
final class StoreUnavailableException extends RateLimiterException implements Runtime
{
    public const int UNREACHABLE = 8310;

    public const int COMMAND_REJECTED = 8311;

    public const int MALFORMED_REPLY = 8312;

    private function __construct(int $code, string $text, ?\Throwable $previous = null)
    {
        parent::__construct(message: self::tagged($code, $text), code: $code, previous: $previous);
    }

    public static function unreachable(\Throwable $previous): self
    {
        return new self(code: self::UNREACHABLE, text: 'Rate-limit store is unreachable.', previous: $previous);
    }

    /**
     * Keeps only the Redis error code, never the reply text. Redis 7 starts
     * the reply with it ("WRONGTYPE …, on @user_script:1."); Redis 5 and 6
     * wrap it ("ERR Error running script (…): @user_script:1: WRONGTYPE …").
     */
    public static function commandRejected(string $error): self
    {
        $kind = match (true) {
            preg_match('/@user_script:\d+:\s+([A-Z]{2,24})\b/', $error, $inner) === 1 => $inner[1],
            preg_match('/^[A-Z]{2,24}(?=\s|$)/', $error, $outer) === 1 => $outer[0],
            default => 'unknown error',
        };

        return new self(self::COMMAND_REJECTED, sprintf('Rate-limit store rejected the command (%s).', $kind));
    }

    public static function malformedReply(): self
    {
        return new self(self::MALFORMED_REPLY, 'Rate-limit store returned a malformed reply.');
    }
}
