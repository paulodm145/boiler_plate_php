<?php

namespace App\Scheduling;

use App\Queue\Job;
use App\Queue\Queue;
use InvalidArgumentException;

/**
 * Tarefas agendadas, declaradas em schedule.php:
 *
 *     $schedule->call('cache:prune', fn () => Cache::pruneExpired())->hourly();
 *     $schedule->job(new GenerateReportJob([...]), 'reports')->cron('0 7 * * 1');
 */
final class Schedule
{
    /** @var array<string, ScheduledTask> */
    private array $tasks = [];

    public function call(string $name, callable $callback): ScheduledTask
    {
        if (isset($this->tasks[$name])) {
            throw new InvalidArgumentException('Ja existe uma tarefa agendada com o nome "' . $name . '".');
        }

        return $this->tasks[$name] = new ScheduledTask($name, $callback);
    }

    /** Enfileira o job no horario (quem roda e o worker, nao o cron). Nome padrao: job:<Classe>. */
    public function job(Job $job, string $queue = 'default', ?string $name = null): ScheduledTask
    {
        $class = get_class($job);
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));

        return $this->call($name ?? 'job:' . $short, static fn () => Queue::push($job, $queue));
    }

    /** @return list<ScheduledTask> */
    public function tasks(): array
    {
        return array_values($this->tasks);
    }
}
