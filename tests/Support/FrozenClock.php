<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Support;

use Psr\Clock\ClockInterface;

/** Deterministic PSR-20 clock starting at 2026-01-01T00:00:00Z (aligned to minute and hour windows). */
final class FrozenClock implements ClockInterface
{
    public function __construct(private int $nowMs = 1_767_225_600_000) {}

    public function now(): \DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat(
            'U.v',
            sprintf('%d.%03d', intdiv($this->nowMs, 1_000), $this->nowMs % 1_000),
        );

        return $at !== false ? $at : throw new \LogicException('Invalid frozen time.');
    }

    public function advance(int $milliseconds): void
    {
        $this->nowMs += $milliseconds;
    }
}
