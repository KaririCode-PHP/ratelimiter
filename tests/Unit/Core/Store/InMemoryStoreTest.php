<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\Core\Store;

use KaririCode\RateLimiter\Core\Algorithm\SlidingWindowLog;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class InMemoryStoreTest extends TestCase
{
    private FrozenClock $clock;

    private InMemoryStore $store;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->store = new InMemoryStore($this->clock);
    }

    public function testOnlyAdmittedConsumptionIsStored(): void
    {
        $bucket = new TokenBucket();
        $quota = Quota::perMinute(1);

        $this->store->evaluate('peeked', $bucket, $quota, 0);
        self::assertCount(0, $this->store, 'a peek stores nothing');

        $this->store->evaluate('used', $bucket, $quota, 1);
        $this->store->evaluate('used', $bucket, $quota, 1);
        self::assertCount(1, $this->store, 'a denial stores nothing more');

        $this->store->clear('used');
        self::assertCount(0, $this->store);
    }

    public function testExpiredStateIsIgnoredBeforeItIsEvicted(): void
    {
        $bucket = new TokenBucket();
        $quota = Quota::perSecond(1);
        self::assertTrue($this->store->evaluate('k', $bucket, $quota, 1)->allowed);
        self::assertFalse($this->store->evaluate('k', $bucket, $quota, 1)->allowed);

        $this->clock->advance(5_000);

        self::assertCount(1, $this->store);
        self::assertSame(1, $this->store->evaluate('k', $bucket, $quota, 0)->remaining);
    }

    #[Group('fail-closed')]
    public function testExpiredKeysAreEvictedAsTheMapGrows(): void
    {
        $log = new SlidingWindowLog();
        $quota = Quota::perSecond(5); // a key is dead 2 s after its last write

        for ($i = 0; $i < 1_024; $i++) {
            $this->store->evaluate('old-' . $i, $log, $quota, 1);
        }
        self::assertCount(1_024, $this->store, 'nothing has expired yet');

        $this->clock->advance(10_000);
        for ($i = 0; $i < 1_024; $i++) {
            $this->store->evaluate('new-' . $i, $log, $quota, 1);
        }

        self::assertCount(1_024, $this->store, 'the 1024 dead keys were swept when the map doubled');
        self::assertSame(5, $this->store->evaluate('old-0', $log, $quota, 0)->remaining);
    }

    public function testLiveKeysAreNeverEvicted(): void
    {
        $log = new SlidingWindowLog();
        $quota = Quota::perHour(5);

        for ($i = 0; $i < 3_000; $i++) {
            $this->store->evaluate('live-' . $i, $log, $quota, 1);
        }

        self::assertCount(3_000, $this->store);
        self::assertSame(4, $this->store->evaluate('live-0', $log, $quota, 0)->remaining);
    }
}
