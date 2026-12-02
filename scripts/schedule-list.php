<?php

declare(strict_types=1);

/* Lista as tarefas de schedule.php com a expressao de cron e a proxima execucao. */

use App\Scheduling\Schedule;

$rootPath = require __DIR__ . '/bootstrap.php';

$schedule = new Schedule();
(require $rootPath . '/schedule.php')($schedule);
$now = new DateTimeImmutable('now');

foreach ($schedule->tasks() as $task) {
    printf(
        "%-30s %-15s proxima: %s%s\n",
        $task->name(),
        $task->expression(),
        $task->cronExpression()->nextRunAfter($now)->format('Y-m-d H:i'),
        $task->allowsOverlapping() ? '  (permite sobreposicao)' : ''
    );
}

echo 'Fuso: ' . date_default_timezone_get() . "\n";
