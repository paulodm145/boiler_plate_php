<?php

namespace App\Queue;

use App\Database\Database;
use Throwable;

/**
 * Jobs que esgotaram as tentativas, sempre no banco (tabela failed_jobs,
 * migration 008), qualquer que seja o driver da fila: falha precisa ser
 * duravel e consultavel.
 */
final class FailedJobRepository
{
    private Database $database;

    public function __construct(?Database $database = null)
    {
        $this->database = $database ?? Database::shared();
    }

    public function database(): Database
    {
        return $this->database;
    }

    public function store(ReservedJob $job, Throwable $error): void
    {
        $uuid = $job->uuid() !== '' ? $job->uuid() : \App\Helpers\Uuid::v4();

        $this->database->execute(
            'INSERT INTO failed_jobs (uuid, queue, payload, exception, failed_at) VALUES (:uuid, :queue, :payload, :exception, :failed_at)',
            [
                'uuid' => $uuid,
                'queue' => $job->queue,
                'payload' => $job->payload,
                'exception' => self::describe($error),
                'failed_at' => gmdate('Y-m-d H:i:s'),
            ]
        );
    }

    /** @return list<array{uuid: string, queue: string, payload: string, exception: string, failed_at: string}> mais recentes primeiro */
    public function all(): array
    {
        return $this->database->fetchAll('SELECT uuid, queue, payload, exception, failed_at FROM failed_jobs ORDER BY failed_at DESC, id DESC');
    }

    public function find(string $uuid): ?array
    {
        return $this->database->fetch('SELECT uuid, queue, payload, exception, failed_at FROM failed_jobs WHERE uuid = :uuid', ['uuid' => $uuid]);
    }

    public function forget(string $uuid): bool
    {
        return $this->database->query('DELETE FROM failed_jobs WHERE uuid = :uuid', ['uuid' => $uuid])->rowCount() > 0;
    }

    /** Apaga os falhos ha mais de $days dias; devolve quantos. */
    public function prune(int $days): int
    {
        return $this->database->query(
            'DELETE FROM failed_jobs WHERE failed_at < :before',
            ['before' => gmdate('Y-m-d H:i:s', time() - $days * 86400)]
        )->rowCount();
    }

    /**
     * Classe, mensagem, arquivo e pilha sem os argumentos das chamadas (que
     * podem ter senha ou dado pessoal), inclusive das excecoes anteriores.
     */
    public static function describe(Throwable $error): string
    {
        $lines = [];

        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if ($current !== $error) {
                $lines[] = 'Causada por:';
            }

            $lines[] = get_class($current) . ': ' . $current->getMessage();
            $lines[] = '  em ' . $current->getFile() . ':' . $current->getLine();

            foreach ($current->getTrace() as $index => $frame) {
                $where = isset($frame['file']) ? $frame['file'] . ':' . ($frame['line'] ?? '?') : '[interno]';
                $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '') . '()';
                $lines[] = '  #' . $index . ' ' . $where . ' ' . $call;
            }
        }

        return implode("\n", $lines);
    }
}
