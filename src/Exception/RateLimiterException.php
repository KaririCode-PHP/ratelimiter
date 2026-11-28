<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Exception;

/**
 * Base of every exception this component throws. getCode() returns an
 * integer in 8300–8399, the range the ecosystem map assigns to the
 * RateLimiter, and the message repeats it as a `[RL_83xx]` prefix so logs
 * stay greppable. Each concrete exception implements exactly one family of
 * kariricode/contract 2.11.0, which is what an edge maps to a response:
 *
 *     8300–8309  ValidationException         Exception\Validation
 *     8310–8319  StoreUnavailableException   Exception\Runtime
 *     8320–8329  UnknownLimiterException     Exception\NotFound
 *     8330–8339  ConfigurationException      Exception\Configuration
 *
 * Ecosystem allocation (non-overlapping, partial map): 1000–1499 AsyncHelper ·
 * 2000–2499 EventLoop · 3000–3049 Async · 4000–4099 Queue · 5100–5199 DataFlow ·
 * 7000–7099 Template · 7100–7199 CircuitBreaker · 8100–8199 EventDispatcher ·
 * 8200–8249 Observability · 8300–8399 RateLimiter · 9100–9199 I18n · 9200–9399 CLI.
 *
 * Preconditions: messages state the rule that was broken and never repeat the
 * rejected value (E-047).
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example: `catch (RateLimiterException $e) { $logger->error($e->getMessage(), ['code' => $e->getCode()]); }`
 *
 * References: Spec V4.3.3 §8.4 and errata E-047; kariricode/contract 2.11.0 (Exception families); ADR-007.
 */
abstract class RateLimiterException extends \RuntimeException
{
    /** `[RL_8300] text`: the code stays greppable in logs, as CB_71xx and TM_70xx do. */
    protected static function tagged(int $code, string $text): string
    {
        return sprintf('[RL_%d] %s', $code, $text);
    }
}
