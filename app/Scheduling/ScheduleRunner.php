<?php

namespace App\Scheduling;

use App\Core\Logger;
use App\Lock\Lock;
use DateTimeImmutable;
use Throwable;

/**
 * Roda as tarefas devidas num minuto. Cada tarefa roda dentro de
 * Lock::attempt('schedule:<nome>') (sem sobreposicao, tambem entre servidores),
 * salvo allowOverlapping(). Falha de uma tarefa vai para o log e nao impede as
 * outras.
 */
final class ScheduleRunner
{
    /** @return array<string, string> nome => ran | skipped_overlap | failed, so das devidas */
    public function runDue(Schedule $schedule, DateTimeImmutable $at): array
    {
        $results = [];

        foreach ($schedule->tasks() as $task) {
            if (!$task->cronExpression()->isDue($at)) {
                continue;
            }

            $results[$task->name()] = $this->runTask($task);
        }

        return $results;
    }

    private function runTask(ScheduledTask $task): string
    {
        $startedAt = microtime(true);

        try {
            if ($task->allowsOverlapping()) {
                ($task->callback())();
            } elseif (!Lock::attempt('schedule:' . $task->name(), $task->callback(), $task->lockSeconds())) {
                Logger::warning('schedule.skipped_overlap', ['task' => $task->name()]);

                return 'skipped_overlap';
            }
        } catch (Throwable $error) {
            Logger::error('schedule.failed', ['task' => $task->name(), 'error' => get_class($error) . ': ' . $error->getMessage()]);

            return 'failed';
        }

        Logger::info('schedule.ran', ['task' => $task->name(), 'ms' => (int) round((microtime(true) - $startedAt) * 1000)]);

        return 'ran';
    }
}
