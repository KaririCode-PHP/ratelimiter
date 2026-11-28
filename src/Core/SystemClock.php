<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Core;

use Psr\Clock\ClockInterface;

/**
 * Wall clock for InMemoryStore outside tests; RedisStore never needs it,
 * because its scripts read Redis TIME (ADR-002).
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the system clock.
 *
 * Example: `new InMemoryStore(new SystemClock())`
 *
 * References: PSR-20; ADR-002.
 */
final readonly class SystemClock implements ClockInterface
{
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
