<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;

/** PSR-14 dispatcher that only records what it receives. */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}
