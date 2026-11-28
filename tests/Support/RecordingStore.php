<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Support;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Contract\RateLimitStore;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;

/** Decorator that records every storage key it is asked to touch. */
final class RecordingStore implements RateLimitStore
{
    /** @var list<string> */
    public array $keys = [];

    public function __construct(private readonly RateLimitStore $inner) {}

    public function evaluate(string $key, Algorithm $algorithm, Quota $quota, int $cost): RateLimitResult
    {
        $this->keys[] = $key;

        return $this->inner->evaluate($key, $algorithm, $quota, $cost);
    }

    public function clear(string $key): void
    {
        $this->keys[] = $key;
        $this->inner->clear($key);
    }
}
