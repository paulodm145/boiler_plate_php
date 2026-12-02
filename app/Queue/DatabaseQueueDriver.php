<?php

namespace App\Queue;

use App\Database\Database;

/**
 * Fila na tabela `jobs` (migration 007), no modelo do Laravel: a reserva e um
 * commit curto (reserved_at + attempts) e a transacao nunca fica aberta
 * enquanto o job roda. O claim muda por banco.
 */
abstract class DatabaseQueueDriver implements QueueDriver
{
    public function __construct(protected readonly Database $database)
    {
    }

    public function database(): Database
    {
        return $this->database;
    }

    public function reserve(array $queues, int $retryAfterSeconds): ?ReservedJob
    {
        $now = gmdate('Y-m-d H:i:s');
        $expired = gmdate('Y-m-d H:i:s', time() - $retryAfterSeconds);

        foreach ($queues as $queue) {
            $row = $this->claim((string) $queue, $now, $expired);

            if ($row !== null) {
                return new ReservedJob(
                    (string) $row['id'],
                    (string) $row['queue'],
                    (string) $row['payload'],
                    (int) $row['attempts'],
                    (string) $row['id']
                );
            }
        }

        return null;
    }

    public function delete(ReservedJob $job): void
    {
        $this->database->execute('DELETE FROM jobs WHERE id = :id', ['id' => (int) $job->reservation]);
    }

    public function release(ReservedJob $job, int $delaySeconds): void
    {
        $this->database->execute(
            'UPDATE jobs SET reserved_at = NULL, available_at = :available_at WHERE id = :id',
            ['available_at' => gmdate('Y-m-d H:i:s', time() + max(0, $delaySeconds)), 'id' => (int) $job->reservation]
        );
    }

    public function size(string $queue): int
    {
        return (int) $this->database->fetch('SELECT COUNT(*) AS total FROM jobs WHERE queue = :queue', ['queue' => $queue])['total'];
    }

    /** @return array{id: mixed, queue: string, payload: string, attempts: mixed}|null */
    abstract protected function claim(string $queue, string $now, string $expired): ?array;

    /** Condicao do claim: livre e disponivel, ou reserva vencida. */
    protected const CLAIMABLE = 'queue = :queue AND ((reserved_at IS NULL AND available_at <= :now) OR reserved_at <= :expired)';
}
