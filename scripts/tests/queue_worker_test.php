<?php

declare(strict_types=1);

use App\Cache\Cache;
use App\Queue\Queue;
use App\Queue\QueueWaiter;
use App\Queue\Worker;
use App\Queue\WorkerOptions;

echo "\nQueue worker\n";

class WorkerTestWaiter implements QueueWaiter
{
    public int $waits = 0;
    public int $resets = 0;

    public function wait(array $queues, int $milliseconds): void
    {
        $this->waits++;
    }

    public function reset(): void
    {
        $this->resets++;
    }
}

/** Banco limpo com jobs, failed_jobs e cache; fachadas apontadas para ele. */
function workerTestSetup(): App\Database\Database
{
    $db = queueTestDatabase();
    runMigrationFixture($db, '006_create_cache_table.sql');
    queueFacadeOn($db);
    Cache::swap($db->driver() === 'pgsql' ? new App\Cache\PostgresCacheStore($db) : new App\Cache\MySqlCacheStore($db));
    QueueTestJob::$handled = [];
    QueueTestJob::$failures = [];

    return $db;
}

function workerTestTeardown(): void
{
    Queue::reset();
    Cache::reset();
}

function workerFor(array $argv = [], ?WorkerTestWaiter $waiter = null, ?callable $clock = null): Worker
{
    return new Worker(WorkerOptions::fromArgv($argv), $waiter ?? new WorkerTestWaiter(), $clock);
}

it('job com sucesso roda, some da fila e devolve processed', function (): void {
    workerTestSetup();

    try {
        Queue::push(new QueueTestJob(['n' => 1]));
        $worker = workerFor();

        assertSame('processed', $worker->runNextJob());
        assertSame([['n' => 1]], QueueTestJob::$handled);
        assertSame(0, Queue::size());
        assertSame(null, $worker->runNextJob(), 'fila vazia');
    } finally {
        workerTestTeardown();
    }
});

it('job que falha volta para a fila com o backoff e falha de vez na ultima tentativa', function (): void {
    $db = workerTestSetup();

    try {
        Queue::push(new QueueTestJob(['fail' => true]));
        $worker = workerFor();

        assertSame('released', $worker->runNextJob());
        $row = $db->fetch('SELECT reserved_at, available_at FROM jobs');
        assertSame(null, $row['reserved_at']);
        $delay = strtotime($row['available_at'] . ' UTC') - time();
        assertTrue($delay >= 8 && $delay <= 10, 'backoff[0] = 10 s, recebido ' . $delay);

        foreach ([2, 3] as $attempt) {
            $db->execute('UPDATE jobs SET available_at = :now', ['now' => gmdate('Y-m-d H:i:s', time() - 1)]);
            $outcome = $worker->runNextJob();
        }

        assertSame('failed', $outcome);
        assertSame(['job de teste falhou'], QueueTestJob::$failures, 'failed() chamado uma vez');
        assertSame(0, Queue::size());
        assertSame(1, count(Queue::failed()));
    } finally {
        workerTestTeardown();
    }
});

it('payload adulterado vai para failed_jobs sem instanciar a classe', function (): void {
    $db = workerTestSetup();

    try {
        Queue::push(new QueueTestJob());
        $db->execute('UPDATE jobs SET payload = :payload', ['payload' => json_encode(['uuid' => 'u-1', 'job' => App\Core\Auth::class, 'data' => []])]);

        assertSame('failed', workerFor()->runNextJob());
        $failed = Queue::failed();
        assertSame('u-1', $failed[0]['uuid']);
        assertContains('InvalidJobPayload', $failed[0]['exception']);
    } finally {
        workerTestTeardown();
    }
});

it('job reservado mais vezes que tries (worker morto no meio) falha sem rodar de novo', function (): void {
    $db = workerTestSetup();

    try {
        Queue::push(new QueueTestJob(['n' => 1]));
        $db->execute('UPDATE jobs SET attempts = 3, reserved_at = :old', ['old' => gmdate('Y-m-d H:i:s', time() - 500)]);

        assertSame('failed', workerFor()->runNextJob());
        assertSame([], QueueTestJob::$handled);
        assertContains('tentativas', Queue::failed()[0]['exception']);
    } finally {
        workerTestTeardown();
    }
});

it('shouldStop: max_jobs, signal, max_time, memory e restart', function (): void {
    workerTestSetup();
    $now = 1000;
    $clock = function () use (&$now): int {
        return $now;
    };

    try {
        Queue::push(new QueueTestJob());
        Queue::push(new QueueTestJob());
        $worker = workerFor(['--max-jobs=2'], null, $clock);
        $worker->runNextJob();
        assertSame(null, $worker->shouldStop());
        $worker->runNextJob();
        assertSame('max_jobs', $worker->shouldStop());

        $worker = workerFor([], null, $clock);
        $worker->stop();
        assertSame('signal', $worker->shouldStop());

        $worker = workerFor(['--max-time=60'], null, $clock);
        $now = 1059;
        assertSame(null, $worker->shouldStop());
        $now = 1060;
        assertSame('max_time', $worker->shouldStop());

        $worker = workerFor(['--memory=1'], null, $clock);
        assertSame('memory', $worker->shouldStop());

        $worker = workerFor([], null, $clock);
        Cache::put('queue:restart', $worker->bootedAt() - 0.5);
        assertSame(null, $worker->shouldStop(), 'restart anterior ao inicio nao conta');
        Cache::put('queue:restart', $worker->bootedAt() + 0.001);
        assertSame('restart', $worker->shouldStop(), 'restart depois do inicio conta, mesmo no mesmo segundo');
    } finally {
        workerTestTeardown();
    }
});

it('run espera no waiter com a fila vazia e para ao receber o sinal', function (): void {
    workerTestSetup();
    $waiter = new class extends WorkerTestWaiter {
        public ?Worker $worker = null;

        public function wait(array $queues, int $milliseconds): void
        {
            parent::wait($queues, $milliseconds);
            $this->worker?->stop();
        }
    };

    try {
        Queue::push(new QueueTestJob());
        $worker = workerFor(['--sleep=1'], $waiter);
        $waiter->worker = $worker;

        assertSame(0, $worker->run());
        assertSame(1, count(QueueTestJob::$handled));
        assertSame(1, $waiter->resets, 'reset depois de processar');
        assertSame(1, $waiter->waits, 'esperou quando a fila esvaziou');
    } finally {
        workerTestTeardown();
    }
});

it('WorkerOptions le as opcoes e recusa valor invalido ou opcao desconhecida', function (): void {
    $options = WorkerOptions::fromArgv(['--queue=high,default', '--sleep=5', '--max-jobs=10', '--max-time=3600', '--memory=256']);

    assertSame(['high', 'default'], $options->queues);
    assertSame(5, $options->sleep);
    assertSame(10, $options->maxJobs);
    assertSame(3600, $options->maxTime);
    assertSame(256, $options->memory);
    assertSame(['default'], WorkerOptions::fromArgv([])->queues);

    assertThrows(fn () => WorkerOptions::fromArgv(['--memory=abc']));
    assertThrows(fn () => WorkerOptions::fromArgv(['--sleeep=3']));
    assertThrows(fn () => WorkerOptions::fromArgv(['--queue=fila com espaco']));
});
