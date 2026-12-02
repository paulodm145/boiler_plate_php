<?php

declare(strict_types=1);

use App\Core\Config;
use App\Database\Database;
use App\Queue\InvalidJobPayload;
use App\Queue\Job;
use App\Queue\MySqlQueueDriver;
use App\Queue\PostgresQueueDriver;
use App\Queue\Queue;
use App\Queue\QueueManager;
use App\Queue\ReservedJob;

require_once __DIR__ . '/fixtures/TestJob.php';

echo "\nQueue\n";

/** Banco de teste vazio com jobs e failed_jobs das migrations reais. */
function queueTestDatabase(): Database
{
    $db = testDatabase();
    runMigrationFixture($db, '007_create_jobs_table.sql');
    runMigrationFixture($db, '008_create_failed_jobs_table.sql');

    return $db;
}

function queueDriverFor(Database $db)
{
    return $db->driver() === 'pgsql' ? new PostgresQueueDriver($db) : new MySqlQueueDriver($db);
}

queueDriverContract(
    'Queue (' . (getenv('TEST_DB_CONNECTION') ?: 'mysql') . ')',
    fn () => queueDriverFor(queueTestDatabase()),
    fn ($first) => queueDriverFor(testConnection()),
    function ($driver, callable $fn): void {
        try {
            $driver->database()->transaction(function () use ($fn): void {
                $fn();
                throw new RuntimeException('rollback do teste');
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'rollback do teste') {
                throw $exception;
            }
        }
    },
    function ($driver, string $id, int $seconds): void {
        $driver->database()->execute(
            'UPDATE jobs SET reserved_at = :at WHERE id = :id',
            ['at' => gmdate('Y-m-d H:i:s', time() - $seconds), 'id' => (int) $id]
        );
    }
);

/** Fachada Queue apontada para um banco de teste limpo. */
function queueFacadeOn(Database $db): void
{
    Queue::swap(queueDriverFor($db), new App\Queue\FailedJobRepository($db));
}

it('Queue::push grava payload JSON com job, data e uuid', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);

    try {
        $uuid = Queue::push(new QueueTestJob(['report' => 'abc']));
        $row = $db->fetch('SELECT queue, payload, attempts FROM jobs');
        $payload = json_decode($row['payload'], true);

        assertSame('default', $row['queue']);
        assertSame(0, (int) $row['attempts']);
        assertSame(['uuid' => $uuid, 'job' => QueueTestJob::class, 'data' => ['report' => 'abc']], $payload);
    } finally {
        Queue::reset();
    }
});

it('Queue::push recusa dado com objeto e nome de fila invalido', function (): void {
    queueFacadeOn(queueTestDatabase());

    try {
        assertThrows(fn () => Queue::push(new QueueTestJob(['obj' => new stdClass()])));
        assertThrows(fn () => Queue::push(new QueueTestJob(), 'fila com espaco'));
        assertThrows(fn () => Queue::push(new QueueTestJob(), str_repeat('a', 65)));
    } finally {
        Queue::reset();
    }
});

it('Queue::push dentro de transacao so grava depois do commit e some no rollback', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);

    try {
        try {
            $db->transaction(function (): void {
                Queue::push(new QueueTestJob());
                throw new RuntimeException('desfaz');
            });
        } catch (RuntimeException $ignored) {
        }
        assertSame(0, Queue::size());

        $db->transaction(function () use ($db): void {
            Queue::push(new QueueTestJob());
            assertSame(0, (int) $db->fetch('SELECT COUNT(*) AS c FROM jobs')['c'], 'ainda nao gravado dentro da transacao');
        });
        assertSame(1, Queue::size());
    } finally {
        Queue::reset();
    }
});

it('Job::fromReserved recria o job com os dados', function (): void {
    $job = Job::fromReserved(new ReservedJob('1', 'default', json_encode(['uuid' => 'u', 'job' => QueueTestJob::class, 'data' => ['a' => 1]]), 1, '1'));

    assertTrue($job instanceof QueueTestJob);
    assertSame(['a' => 1], $job->data());
});

it('Job::fromReserved recusa classe que nao e Job, inexistente ou payload quebrado', function (): void {
    foreach ([
        json_encode(['uuid' => 'u', 'job' => App\Core\Auth::class, 'data' => []]),
        json_encode(['uuid' => 'u', 'job' => 'App\\Jobs\\NaoExiste', 'data' => []]),
        json_encode(['uuid' => 'u', 'job' => QueueTestJob::class, 'data' => 'nao e array']),
        '{quebrado',
    ] as $payload) {
        try {
            Job::fromReserved(new ReservedJob('1', 'default', $payload, 1, '1'));
            throw new RuntimeException('deveria ter lancado para ' . $payload);
        } catch (InvalidJobPayload $expected) {
        }
    }
});

it('Job::backoffFor usa o backoff da tentativa e repete o ultimo', function (): void {
    $job = new QueueTestJob();

    assertSame(10, $job->backoffFor(1));
    assertSame(60, $job->backoffFor(2));
    assertSame(60, $job->backoffFor(7));
});

it('Queue::fail grava failed_jobs, apaga de jobs e guarda a excecao sem argumentos', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);

    try {
        $uuid = Queue::push(new QueueTestJob(['x' => 1]), 'emails');
        $job = Queue::reserve(['emails']);
        Queue::fail($job, new RuntimeException('deu ruim'));

        assertSame(0, Queue::size('emails'));
        $failed = Queue::failed();
        assertSame(1, count($failed));
        assertSame($uuid, $failed[0]['uuid']);
        assertSame('emails', $failed[0]['queue']);
        assertContains('RuntimeException: deu ruim', $failed[0]['exception']);
    } finally {
        Queue::reset();
    }
});

it('Queue::retry devolve os falhos para a fila com attempts zerado', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);

    try {
        $first = Queue::push(new QueueTestJob(['n' => 1]));
        Queue::push(new QueueTestJob(['n' => 2]));
        Queue::fail(Queue::reserve(['default']), new RuntimeException('a'));
        Queue::fail(Queue::reserve(['default']), new RuntimeException('b'));

        assertSame(1, Queue::retry($first));
        assertSame(1, Queue::retry('all'));
        assertSame([], Queue::failed());
        assertSame(2, Queue::size());
        assertSame(1, Queue::reserve(['default'])->attempts);
        assertSame(0, Queue::retry('uuid-inexistente'));
    } finally {
        Queue::reset();
    }
});

it('Queue::forgetFailed e pruneFailed por idade', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);

    try {
        $old = Queue::push(new QueueTestJob());
        $recent = Queue::push(new QueueTestJob());
        $gone = Queue::push(new QueueTestJob());
        foreach ([1, 2, 3] as $ignored) {
            Queue::fail(Queue::reserve(['default']), new RuntimeException('x'));
        }
        $db->execute('UPDATE failed_jobs SET failed_at = :at WHERE uuid = :uuid', ['at' => gmdate('Y-m-d H:i:s', time() - 40 * 86400), 'uuid' => $old]);

        assertTrue(Queue::forgetFailed($gone));
        assertFalse(Queue::forgetFailed($gone));
        assertSame(1, Queue::pruneFailed(30));
        assertSame([$recent], array_column(Queue::failed(), 'uuid'));
    } finally {
        Queue::reset();
    }
});

it('QueueManager escolhe o driver pelo banco e recusa redis por enquanto', function (): void {
    $db = testConnection();
    $expected = $db->driver() === 'pgsql' ? PostgresQueueDriver::class : MySqlQueueDriver::class;
    assertSame($expected, get_class((new QueueManager($db))->driver()));

    try {
        Config::set('queue.driver', 'redis');
        try {
            (new QueueManager($db))->driver();
            throw new RuntimeException('deveria ter lancado');
        } catch (RuntimeException $exception) {
            assertContains('redis ainda nao implementado', $exception->getMessage());
        }
    } finally {
        Config::reset('queue');
    }
});

it('Postgres: NOTIFY so chega ao LISTEN depois do commit', function (): void {
    $db = queueTestDatabase();

    if ($db->driver() !== 'pgsql') {
        return;
    }

    $listener = testConnection();
    $listener->pdo()->exec('LISTEN jobs');
    queueFacadeOn($db);

    try {
        try {
            $db->transaction(function (): void {
                Queue::push(new QueueTestJob());
                throw new RuntimeException('desfaz');
            });
        } catch (RuntimeException $ignored) {
        }
        assertSame(false, $listener->pdo()->pgsqlGetNotify(PDO::FETCH_ASSOC, 200), 'rollback nao notifica');

        $db->transaction(fn () => Queue::push(new QueueTestJob(), 'emails'));
        $notice = $listener->pdo()->pgsqlGetNotify(PDO::FETCH_ASSOC, 1000);
        assertSame('jobs', $notice['message']);
        assertSame('emails', $notice['payload']);
    } finally {
        Queue::reset();
    }
});
