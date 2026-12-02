<?php

namespace App\Queue;

use App\Cache\Cache;
use App\Core\Logger;
use RuntimeException;
use Throwable;

/**
 * Worker da fila. O loop (run) so encadeia shouldStop -> runNextJob -> wait;
 * runNextJob e shouldStop sao testaveis sem loop e sem sinais.
 *
 * Cada job: reserva (commit curto) -> roda com alarme de timeout -> apaga
 * (sucesso), devolve com backoff (falha com tentativas sobrando) ou grava em
 * failed_jobs (ultima tentativa, payload invalido ou reservado mais vezes que
 * tries, o que indica worker morto no meio do job).
 */
final class Worker
{
    private int $startedAt;
    private float $bootedAt;
    private int $handled = 0;
    private bool $stopRequested = false;
    private ?array $current = null;

    /** @var callable(): int */
    private $clock;

    public function __construct(
        private readonly WorkerOptions $options,
        private ?QueueWaiter $waiter = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->startedAt = ($this->clock)();
        $this->bootedAt = microtime(true);
    }

    /** Instante (microtime) em que o worker subiu; comparado com o sinal de queue-restart. */
    public function bootedAt(): float
    {
        return $this->bootedAt;
    }

    /** Loop ate um motivo de parada. Codigo de saida: 0 parada normal, 1 erro. */
    public function run(): int
    {
        $this->installTimeoutHandler();
        Logger::info('queue.worker.started', ['queues' => $this->options->queues, 'pid' => getmypid()]);

        try {
            while (($reason = $this->shouldStop()) === null) {
                if ($this->runNextJob() === null) {
                    $this->waiter()->wait($this->options->queues, $this->options->sleep * 1000);
                } else {
                    $this->waiter()->reset();
                }
            }
        } catch (Throwable $error) {
            // Banco fora do ar, por exemplo: sai com erro e o supervisor sobe outro.
            Logger::error('queue.worker.crashed', ['error' => get_class($error) . ': ' . $error->getMessage()]);

            return 1;
        }

        Logger::info('queue.worker.stopped', ['reason' => $reason, 'jobs' => $this->handled]);

        return 0;
    }

    /** Pede parada graciosa: termina o job atual e sai (handler de SIGTERM/SIGINT/SIGQUIT). */
    public function stop(): void
    {
        $this->stopRequested = true;
    }

    /** Motivo para parar agora, ou null: signal, max_jobs, max_time, memory, restart. */
    public function shouldStop(): ?string
    {
        if ($this->stopRequested) {
            return 'signal';
        }

        if ($this->options->maxJobs > 0 && $this->handled >= $this->options->maxJobs) {
            return 'max_jobs';
        }

        if ($this->options->maxTime > 0 && ($this->clock)() - $this->startedAt >= $this->options->maxTime) {
            return 'max_time';
        }

        if (memory_get_usage(true) / 1048576 >= $this->options->memory) {
            return 'memory';
        }

        try {
            $restartAt = Cache::get('queue:restart');
        } catch (Throwable $error) {
            $restartAt = null;
        }

        // Microssegundos: um restart no mesmo segundo em que o worker subiu conta
        // so se veio depois dele (com >= em segundos, o substituto sairia na hora
        // e o Supervisor poderia marcar o processo como FATAL).
        if ((is_int($restartAt) || is_float($restartAt)) && $restartAt > $this->bootedAt) {
            return 'restart';
        }

        return null;
    }

    /** Processa um job: processed, released, failed; null com a fila vazia. */
    public function runNextJob(): ?string
    {
        $reserved = Queue::reserve($this->options->queues);

        if ($reserved === null) {
            return null;
        }

        $this->handled++;
        Logger::setRequestId(bin2hex(random_bytes(4)));
        $context = ['job' => $reserved->jobClass(), 'uuid' => $reserved->uuid(), 'queue' => $reserved->queue, 'attempt' => $reserved->attempts];

        try {
            $job = Job::fromReserved($reserved);
        } catch (InvalidJobPayload $error) {
            Queue::fail($reserved, $error);
            Logger::error('queue.invalid_payload', $context + ['error' => $error->getMessage()]);

            return 'failed';
        }

        if ($reserved->attempts > $job->tries) {
            $error = new RuntimeException(
                'Job reservado ' . $reserved->attempts . ' vezes, acima de ' . $job->tries . ' tentativas: o worker provavelmente morreu no meio (timeout ou queda).'
            );
            Queue::fail($reserved, $error);
            $this->notifyFailed($job, $error, $context);

            return 'failed';
        }

        $startedAt = microtime(true);
        $this->current = $context + ['timeout' => $job->timeout];
        $this->alarm($job->timeout);

        try {
            $job->handle();
        } catch (Throwable $error) {
            $this->alarm(0);
            $this->current = null;

            return $this->handleFailure($reserved, $job, $error, $context);
        }

        $this->alarm(0);
        $this->current = null;
        Queue::delete($reserved);
        Logger::info('queue.processed', $context + ['ms' => (int) round((microtime(true) - $startedAt) * 1000)]);

        return 'processed';
    }

    private function handleFailure(ReservedJob $reserved, Job $job, Throwable $error, array $context): string
    {
        if ($reserved->attempts >= $job->tries) {
            Queue::fail($reserved, $error);
            $this->notifyFailed($job, $error, $context);

            return 'failed';
        }

        $delay = $job->backoffFor($reserved->attempts);
        Queue::release($reserved, $delay);
        Logger::warning('queue.released', $context + ['delay' => $delay, 'error' => get_class($error) . ': ' . $error->getMessage()]);

        return 'released';
    }

    private function notifyFailed(Job $job, Throwable $error, array $context): void
    {
        Logger::error('queue.failed', $context + ['error' => get_class($error) . ': ' . $error->getMessage()]);

        try {
            $job->failed($error);
        } catch (Throwable $hookError) {
            Logger::error('queue.failed_hook', $context + ['error' => get_class($hookError) . ': ' . $hookError->getMessage()]);
        }
    }

    private function waiter(): QueueWaiter
    {
        return $this->waiter ??= Queue::manager()->waiter();
    }

    /** SIGALRM do timeout: loga o job e mata o processo; o job volta pela reserva vencida. */
    private function installTimeoutHandler(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function (): void {
            Logger::error('queue.timeout', $this->current ?? []);
            exit(1);
        });
    }

    private function alarm(int $seconds): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm($seconds);
        }
    }
}
