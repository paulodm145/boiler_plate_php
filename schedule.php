<?php

/*
 * Tarefas agendadas do projeto. O cron do servidor chama, a cada minuto:
 *
 *     * * * * * cd /caminho/do/projeto && php scripts/schedule-run.php >> /dev/null 2>&1
 *
 * Horarios no fuso de date.timezone. Cada tarefa roda sem sobreposicao (lock),
 * salvo ->allowOverlapping(). Tarefa pesada: prefira ->job(...) e deixe o worker rodar.
 */

use App\Cache\Cache;
use App\Queue\Queue;
use App\Scheduling\Schedule;
use App\Services\Storage\UploadService;

return function (Schedule $schedule): void {
    // Core do boilerplate.
    $schedule->call('cache:prune', fn () => Cache::pruneExpired())->hourly();
    $schedule->call('queue:prune-failed', fn () => Queue::pruneFailed(30))->dailyAt('03:10');
    $schedule->call('uploads:stale', fn () => (new UploadService())->removeStaleStaging(time() - 3600))->everyFifteenMinutes();

    // Tarefas do projeto abaixo.
};
