<?php

namespace App\Queue;

/** Espera por polling com backoff: comeca em 200 ms e dobra ate o --sleep. */
final class PollingWaiter implements QueueWaiter
{
    private const START_MS = 200;

    private int $current = self::START_MS;

    public function wait(array $queues, int $milliseconds): void
    {
        $sleep = max(1, min($this->current, $milliseconds));
        usleep($sleep * 1000);
        $this->current = min($this->current * 2, max(self::START_MS, $milliseconds));
    }

    public function reset(): void
    {
        $this->current = self::START_MS;
    }
}
