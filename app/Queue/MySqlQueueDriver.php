<?php

namespace App\Queue;

/**
 * Claim em duas instrucoes numa transacao curta (o MySQL nao aceita subquery
 * da propria tabela no UPDATE): SELECT ... FOR UPDATE SKIP LOCKED e UPDATE
 * pelo id. MySQL 8.0.1+ ou MariaDB 10.6+.
 */
final class MySqlQueueDriver extends DatabaseQueueDriver
{
    public function push(string $queue, string $payload, int $delaySeconds): string
    {
        $now = time();
        $this->database->execute(
            'INSERT INTO jobs (queue, payload, attempts, reserved_at, available_at, created_at)
             VALUES (:queue, :payload, 0, NULL, :available_at, :created_at)',
            [
                'queue' => $queue,
                'payload' => $payload,
                'available_at' => gmdate('Y-m-d H:i:s', $now + max(0, $delaySeconds)),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]
        );

        return $this->database->lastInsertId();
    }

    protected function claim(string $queue, string $now, string $expired): ?array
    {
        return $this->database->transaction(function () use ($queue, $now, $expired): ?array {
            $row = $this->database->fetch(
                'SELECT id, queue, payload, attempts FROM jobs WHERE ' . self::CLAIMABLE . '
                 ORDER BY id LIMIT 1
                 FOR UPDATE SKIP LOCKED',
                ['queue' => $queue, 'now' => $now, 'expired' => $expired]
            );

            if ($row === null) {
                return null;
            }

            $this->database->execute(
                'UPDATE jobs SET reserved_at = :reserved_at, attempts = attempts + 1 WHERE id = :id',
                ['reserved_at' => $now, 'id' => $row['id']]
            );
            $row['attempts'] = (int) $row['attempts'] + 1;

            return $row;
        });
    }
}
