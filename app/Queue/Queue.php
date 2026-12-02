<?php

namespace App\Queue;

use App\Core\Config;
use App\Database\Database;
use App\Helpers\Json;
use App\Helpers\Uuid;
use InvalidArgumentException;
use Throwable;

/**
 * Fachada da fila:
 *
 *     Queue::push(new GenerateReportJob(['report_uuid' => $uuid]));
 *     Queue::push($job, 'emails', delay: 30);
 *
 * O job so e gravado depois do commit da transacao em andamento (afterCommit),
 * entao o worker nunca le dados que ainda nao existem. Falhas ficam em
 * failed_jobs (Queue::failed/retry/forgetFailed/pruneFailed).
 */
final class Queue
{
    private const QUEUE_NAME = '/^[A-Za-z0-9_.:-]{1,64}$/';

    private static ?QueueManager $manager = null;

    private function __construct()
    {
    }

    /** Enfileira e devolve o uuid do job. */
    public static function push(Job $job, string $queue = 'default', int $delay = 0): string
    {
        if (preg_match(self::QUEUE_NAME, $queue) !== 1) {
            throw new InvalidArgumentException('Nome de fila invalido: use ate 64 letras, numeros, _ . : -');
        }

        $uuid = Uuid::v4();
        $payload = Json::encode(['uuid' => $uuid, 'job' => get_class($job), 'data' => $job->data()]);
        $driver = self::manager()->driver();

        self::transactions($driver)->afterCommit(static function () use ($driver, $queue, $payload, $delay): void {
            $driver->push($queue, $payload, max(0, $delay));
        });

        return $uuid;
    }

    public static function reserve(array $queues): ?ReservedJob
    {
        return self::manager()->driver()->reserve($queues, (int) Config::get('queue.retry_after', 90));
    }

    public static function delete(ReservedJob $job): void
    {
        self::manager()->driver()->delete($job);
    }

    public static function release(ReservedJob $job, int $delay): void
    {
        self::manager()->driver()->release($job, $delay);
    }

    /** Grava em failed_jobs e tira da fila, na mesma transacao quando o driver e o banco. */
    public static function fail(ReservedJob $job, Throwable $error): void
    {
        $failedJobs = self::manager()->failedJobs();

        $failedJobs->database()->transaction(function () use ($failedJobs, $job, $error): void {
            $failedJobs->store($job, $error);
            self::manager()->driver()->delete($job);
        });
    }

    public static function size(string $queue = 'default'): int
    {
        return self::manager()->driver()->size($queue);
    }

    /** @return list<array{uuid: string, queue: string, payload: string, exception: string, failed_at: string}> */
    public static function failed(): array
    {
        return self::manager()->failedJobs()->all();
    }

    /** Devolve um falho (pelo uuid) ou todos ('all') para a fila, com tentativas zeradas. Devolve quantos. */
    public static function retry(string $uuidOrAll): int
    {
        $failedJobs = self::manager()->failedJobs();
        $rows = $uuidOrAll === 'all' ? $failedJobs->all() : array_filter([$failedJobs->find($uuidOrAll)]);
        $count = 0;

        foreach (array_reverse($rows) as $row) {
            $failedJobs->database()->transaction(function () use ($failedJobs, $row): void {
                self::manager()->driver()->push((string) $row['queue'], (string) $row['payload'], 0);
                $failedJobs->forget((string) $row['uuid']);
            });
            $count++;
        }

        return $count;
    }

    public static function forgetFailed(string $uuid): bool
    {
        return self::manager()->failedJobs()->forget($uuid);
    }

    public static function pruneFailed(int $days): int
    {
        return self::manager()->failedJobs()->prune($days);
    }

    /** Usa este driver (e repositorio de falhos) ate o reset() (testes). */
    public static function swap(QueueDriver $driver, ?FailedJobRepository $failedJobs = null): void
    {
        $manager = new QueueManager();
        $manager->use($driver, $failedJobs);
        self::$manager = $manager;
    }

    public static function reset(): void
    {
        self::$manager = null;
    }

    public static function manager(): QueueManager
    {
        return self::$manager ??= app(QueueManager::class);
    }

    /** Conexao cuja transacao adia o push: a da propria fila quando ela esta no banco. */
    private static function transactions(QueueDriver $driver): Database
    {
        return $driver instanceof DatabaseQueueDriver ? $driver->database() : Database::shared();
    }
}
