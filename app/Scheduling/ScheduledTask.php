<?php

namespace App\Scheduling;

use InvalidArgumentException;

/** Uma tarefa do schedule.php, com a frequencia definida pelos atalhos ou por cron(). */
final class ScheduledTask
{
    private string $expression = '* * * * *';
    private bool $overlapping = false;
    private int $lockSeconds = 3600;

    /** @var callable */
    private $callback;

    public function __construct(private readonly string $name, callable $callback)
    {
        $this->callback = $callback;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function expression(): string
    {
        return $this->expression;
    }

    public function cronExpression(): CronExpression
    {
        return new CronExpression($this->expression);
    }

    public function callback(): callable
    {
        return $this->callback;
    }

    public function allowsOverlapping(): bool
    {
        return $this->overlapping;
    }

    public function lockSeconds(): int
    {
        return $this->lockSeconds;
    }

    public function cron(string $expression): self
    {
        $this->expression = (new CronExpression($expression))->expression();

        return $this;
    }

    public function everyMinute(): self
    {
        return $this->cron('* * * * *');
    }

    public function everyFiveMinutes(): self
    {
        return $this->cron('*/5 * * * *');
    }

    public function everyFifteenMinutes(): self
    {
        return $this->cron('*/15 * * * *');
    }

    public function hourly(): self
    {
        return $this->cron('0 * * * *');
    }

    public function hourlyAt(int $minute): self
    {
        return $this->cron($minute . ' * * * *');
    }

    public function daily(): self
    {
        return $this->cron('0 0 * * *');
    }

    /** Horario no fuso da aplicacao (date.timezone), formato HH:MM. */
    public function dailyAt(string $time): self
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $match) !== 1) {
            throw new InvalidArgumentException('Horario invalido em dailyAt: "' . $time . '" (use HH:MM).');
        }

        return $this->cron((int) $match[2] . ' ' . (int) $match[1] . ' * * *');
    }

    /** Domingo a meia-noite. */
    public function weekly(): self
    {
        return $this->cron('0 0 * * 0');
    }

    public function monthly(): self
    {
        return $this->cron('0 0 1 * *');
    }

    /** Deixa rodar mesmo se a execucao anterior ainda nao terminou (padrao: nao deixa). */
    public function allowOverlapping(): self
    {
        $this->overlapping = true;

        return $this;
    }

    /** Tempo maximo do lock contra sobreposicao se o processo morrer (Redis; o banco libera ao cair a conexao). */
    public function lockFor(int $seconds): self
    {
        $this->lockSeconds = max(1, $seconds);

        return $this;
    }
}
