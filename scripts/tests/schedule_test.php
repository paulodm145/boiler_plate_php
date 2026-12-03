<?php

declare(strict_types=1);

use App\Lock\Lock;
use App\Lock\MySqlLockProvider;
use App\Lock\PostgresLockProvider;
use App\Queue\Queue;
use App\Scheduling\Schedule;
use App\Scheduling\ScheduleRunner;

echo "\nSchedule\n";

function scheduleLockProvider()
{
    $db = testConnection();

    return $db->driver() === 'pgsql' ? new PostgresLockProvider($db) : new MySqlLockProvider($db);
}

it('atalhos de frequencia viram a expressao certa', function (): void {
    $schedule = new Schedule();

    assertSame('* * * * *', $schedule->call('a', fn () => null)->expression());
    assertSame('*/5 * * * *', $schedule->call('b', fn () => null)->everyFiveMinutes()->expression());
    assertSame('*/15 * * * *', $schedule->call('c', fn () => null)->everyFifteenMinutes()->expression());
    assertSame('0 * * * *', $schedule->call('d', fn () => null)->hourly()->expression());
    assertSame('25 * * * *', $schedule->call('e', fn () => null)->hourlyAt(25)->expression());
    assertSame('0 0 * * *', $schedule->call('f', fn () => null)->daily()->expression());
    assertSame('10 3 * * *', $schedule->call('g', fn () => null)->dailyAt('03:10')->expression());
    assertSame('0 0 * * 0', $schedule->call('h', fn () => null)->weekly()->expression());
    assertSame('0 0 1 * *', $schedule->call('i', fn () => null)->monthly()->expression());
    assertSame('0 7 * * 1', $schedule->call('j', fn () => null)->cron('0 7 * * 1')->expression());
    assertThrows(fn () => $schedule->call('k', fn () => null)->dailyAt('25:00'));
});

it('duas tarefas com o mesmo nome lancam erro ao registrar', function (): void {
    $schedule = new Schedule();
    $schedule->call('limpeza', fn () => null);

    assertThrows(fn () => $schedule->call('limpeza', fn () => null));
});

it('runDue roda so as tarefas devidas no minuto', function (): void {
    Lock::swap(scheduleLockProvider());
    $ran = [];
    $schedule = new Schedule();
    $schedule->call('a cada minuto', function () use (&$ran): void {
        $ran[] = 'minuto';
    });
    $schedule->call('as 3h10', function () use (&$ran): void {
        $ran[] = '3h10';
    })->dailyAt('03:10');

    try {
        $result = (new ScheduleRunner())->runDue($schedule, cronAt('2026-12-02 13:47'));

        assertSame(['a cada minuto' => 'ran'], $result);
        assertSame(['minuto'], $ran);
    } finally {
        Lock::reset();
    }
});

it('tarefa que lanca nao impede as seguintes e devolve failed', function (): void {
    Lock::swap(scheduleLockProvider());
    $ran = [];
    $schedule = new Schedule();
    $schedule->call('quebra', function (): void {
        throw new RuntimeException('falhou');
    });
    $schedule->call('depois', function () use (&$ran): void {
        $ran[] = 'depois';
    });

    try {
        $result = (new ScheduleRunner())->runDue($schedule, cronAt('2026-12-02 13:47'));

        assertSame(['quebra' => 'failed', 'depois' => 'ran'], $result);
        assertSame(['depois'], $ran);
    } finally {
        Lock::reset();
    }
});

it('tarefa com o lock nas maos de outro processo e pulada (sem sobreposicao)', function (): void {
    $holder = scheduleLockProvider();
    $token = $holder->acquire('schedule:lenta', 60);
    Lock::swap(scheduleLockProvider());
    $ran = false;
    $schedule = new Schedule();
    $schedule->call('lenta', function () use (&$ran): void {
        $ran = true;
    });

    try {
        assertSame(['lenta' => 'skipped_overlap'], (new ScheduleRunner())->runDue($schedule, cronAt('2026-12-02 13:47')));
        assertFalse($ran);
    } finally {
        $holder->release('schedule:lenta', $token);
        Lock::reset();
    }
});

it('allowOverlapping roda mesmo com o lock ocupado', function (): void {
    $holder = scheduleLockProvider();
    $token = $holder->acquire('schedule:livre', 60);
    Lock::swap(scheduleLockProvider());
    $schedule = new Schedule();
    $schedule->call('livre', fn () => null)->allowOverlapping();

    try {
        assertSame(['livre' => 'ran'], (new ScheduleRunner())->runDue($schedule, cronAt('2026-12-02 13:47')));
    } finally {
        $holder->release('schedule:livre', $token);
        Lock::reset();
    }
});

it('Schedule::job enfileira o job em vez de rodar no cron', function (): void {
    $db = queueTestDatabase();
    queueFacadeOn($db);
    Lock::swap(scheduleLockProvider());
    QueueTestJob::$handled = [];
    $schedule = new Schedule();
    $schedule->job(new QueueTestJob(['relatorio' => 'semanal']), 'reports')->cron('0 7 * * 1');

    try {
        $result = (new ScheduleRunner())->runDue($schedule, cronAt('2026-11-30 07:00'));

        assertSame(['job:QueueTestJob' => 'ran'], $result);
        assertSame([], QueueTestJob::$handled, 'nao roda no cron');
        assertSame(1, Queue::size('reports'));
    } finally {
        Queue::reset();
        Lock::reset();
    }
});

it('schedule.php do projeto carrega e tem as tarefas do core', function (): void {
    $schedule = new Schedule();
    (require dirname(__DIR__, 2) . '/schedule.php')($schedule);
    $names = array_map(fn ($task) => $task->name(), $schedule->tasks());

    foreach (['cache:prune', 'queue:prune-failed', 'jwt:prune', 'uploads:stale'] as $expected) {
        assertTrue(in_array($expected, $names, true), $expected);
    }
});
