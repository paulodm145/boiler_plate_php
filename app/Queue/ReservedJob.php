<?php

namespace App\Queue;

/** Job reservado por um worker (spec de drivers). */
final class ReservedJob
{
    public function __construct(
        public readonly string $id,
        public readonly string $queue,
        public readonly string $payload,      // JSON: uuid, job, data
        public readonly int $attempts,        // ja conta esta reserva
        public readonly string $reservation,  // opaco: no banco, o id; no Redis, o payload reservado exato
    ) {
    }

    /** uuid do payload, ou '' se o payload estiver quebrado. */
    public function uuid(): string
    {
        $decoded = json_decode($this->payload, true);

        return is_array($decoded) && is_string($decoded['uuid'] ?? null) ? $decoded['uuid'] : '';
    }

    /** Classe declarada no payload, ou '' se quebrado. */
    public function jobClass(): string
    {
        $decoded = json_decode($this->payload, true);

        return is_array($decoded) && is_string($decoded['job'] ?? null) ? $decoded['job'] : '';
    }
}
