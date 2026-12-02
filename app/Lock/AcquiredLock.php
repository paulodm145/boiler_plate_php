<?php

namespace App\Lock;

/** Lock adquirido por Lock::acquire(). release() e idempotente. */
final class AcquiredLock
{
    private bool $released = false;

    public function __construct(
        private readonly LockProvider $provider,
        private readonly string $name,
        private readonly string $token,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        $this->provider->release($this->name, $this->token);
    }
}
