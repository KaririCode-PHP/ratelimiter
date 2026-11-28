<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Support;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Contract\RateLimitStore;
use KaririCode\RateLimiter\Exception\StoreUnavailableException;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;

/** Store whose backend is always down. */
final class FailingStore implements RateLimitStore
{
    public function evaluate(string $key, Algorithm $algorithm, Quota $quota, int $cost): RateLimitResult
    {
        throw StoreUnavailableException::unreachable(new \RuntimeException('connection refused'));
    }

    public function clear(string $key): void
    {
        throw StoreUnavailableException::unreachable(new \RuntimeException('connection refused'));
    }
}
