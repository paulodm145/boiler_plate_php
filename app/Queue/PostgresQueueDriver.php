<?php

namespace App\Queue;

/** Claim numa instrucao so: UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED) RETURNING. */
final class PostgresQueueDriver extends DatabaseQueueDriver
{
    public function push(string $queue, string $payload, int $delaySeconds): string
    {
        $now = time();
        $row = $this->database->fetch(
            'INSERT INTO jobs (queue, payload, attempts, reserved_at, available_at, created_at)
             VALUES (:queue, :payload, 0, NULL, :available_at, :created_at) RETURNING id',
            [
                'queue' => $queue,
                'payload' => $payload,
                'available_at' => gmdate('Y-m-d H:i:s', $now + max(0, $delaySeconds)),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]
        );

        return (string) $row['id'];
    }

    protected function claim(string $queue, string $now, string $expired): ?array
    {
        return $this->database->fetch(
            'UPDATE jobs SET reserved_at = :reserved_at, attempts = attempts + 1
             WHERE id = (
                SELECT id FROM jobs WHERE ' . self::CLAIMABLE . '
                ORDER BY id LIMIT 1
                FOR UPDATE SKIP LOCKED
             )
             RETURNING id, queue, payload, attempts',
            ['reserved_at' => $now, 'queue' => $queue, 'now' => $now, 'expired' => $expired]
        );
    }
}
