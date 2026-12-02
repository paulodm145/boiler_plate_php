<?php

declare(strict_types=1);

/*
 * Roda as tarefas de schedule.php devidas neste minuto. Uma linha no cron:
 *
 *     * * * * * cd /caminho/do/projeto && php scripts/schedule-run.php >> /dev/null 2>&1
 *
 * Sai com 1 se alguma tarefa falhou (o detalhe vai para storage/logs).
 */

use App\Scheduling\Schedule;
use App\Scheduling\ScheduleRunner;

$rootPath = require __DIR__ . '/bootstrap.php';

$schedule = new Schedule();
(require $rootPath . '/schedule.php')($schedule);

$now = new DateTimeImmutable('now');
$minute = $now->setTime((int) $now->format('G'), (int) $now->format('i'));
$results = (new ScheduleRunner())->runDue($schedule, $minute);

foreach ($results as $name => $outcome) {
    echo $minute->format('Y-m-d H:i') . ' ' . $name . ': ' . $outcome . "\n";
}

exit(in_array('failed', $results, true) ? 1 : 0);
