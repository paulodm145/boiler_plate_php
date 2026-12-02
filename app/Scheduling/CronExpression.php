<?php

namespace App\Scheduling;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Expressao de cron de 5 campos (minuto hora dia-do-mes mes dia-da-semana),
 * com *, listas (1,15), intervalos (1-5) e passos (*\/15, 9-18/3). Dia da
 * semana 0 ou 7 = domingo. Sem nomes (JAN, MON). Como no cron: com dia do
 * mes E dia da semana restritos, basta um dos dois casar.
 */
final class CronExpression
{
    private const FIELDS = [
        ['minuto', 0, 59],
        ['hora', 0, 23],
        ['dia do mes', 1, 31],
        ['mes', 1, 12],
        ['dia da semana', 0, 7],
    ];

    /** @var list<array<int, true>> valores aceitos por campo */
    private array $sets = [];

    /** @var list<bool> campo diferente de "*" */
    private array $restricted = [];

    public function __construct(private readonly string $expression)
    {
        $parts = preg_split('/\s+/', trim($expression));

        if ($parts === false || count($parts) !== 5) {
            throw new InvalidArgumentException('Expressao de cron precisa de 5 campos (minuto hora dia mes dia-da-semana): "' . $expression . '".');
        }

        foreach ($parts as $index => $part) {
            [$label, $min, $max] = self::FIELDS[$index];
            $this->sets[$index] = self::parseField($part, $label, $min, $max);
            $this->restricted[$index] = $part !== '*';
        }

        if (isset($this->sets[4][7])) {
            $this->sets[4][0] = true;
        }
    }

    public function expression(): string
    {
        return $this->expression;
    }

    public function isDue(DateTimeImmutable $at): bool
    {
        return isset($this->sets[0][(int) $at->format('i')])
            && isset($this->sets[1][(int) $at->format('G')])
            && isset($this->sets[3][(int) $at->format('n')])
            && $this->dayMatches($at);
    }

    /** Proxima execucao depois de $at (no minuto cheio seguinte em diante), no fuso de $at. */
    public function nextRunAfter(DateTimeImmutable $at): DateTimeImmutable
    {
        $time = $at->setTime((int) $at->format('G'), (int) $at->format('i'))->add(new DateInterval('PT1M'));
        $limit = $at->add(new DateInterval('P5Y'));

        while ($time <= $limit) {
            if (!isset($this->sets[3][(int) $time->format('n')])) {
                $time = $time->modify('first day of next month')->setTime(0, 0);
                continue;
            }

            if (!$this->dayMatches($time)) {
                $time = $time->modify('+1 day')->setTime(0, 0);
                continue;
            }

            if (!isset($this->sets[1][(int) $time->format('G')])) {
                $time = $time->setTime((int) $time->format('G'), 0)->add(new DateInterval('PT1H'));
                continue;
            }

            if (!isset($this->sets[0][(int) $time->format('i')])) {
                $time = $time->add(new DateInterval('PT1M'));
                continue;
            }

            return $time;
        }

        throw new InvalidArgumentException('Expressao de cron nunca casa nos proximos 5 anos: "' . $this->expression . '".');
    }

    private function dayMatches(DateTimeImmutable $at): bool
    {
        $dom = isset($this->sets[2][(int) $at->format('j')]);
        $dow = isset($this->sets[4][(int) $at->format('w')]);

        if ($this->restricted[2] && $this->restricted[4]) {
            return $dom || $dow;
        }

        return $dom && $dow;
    }

    /** @return array<int, true> */
    private static function parseField(string $field, string $label, int $min, int $max): array
    {
        $values = [];

        foreach (explode(',', $field) as $item) {
            if (preg_match('/^(\*|(\d+)(?:-(\d+))?)(?:\/(\d+))?$/', $item, $match) !== 1) {
                throw new InvalidArgumentException('Campo ' . $label . ' invalido: "' . $item . '".');
            }

            $step = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : 1;

            if ($match[1] === '*') {
                [$from, $to] = [$min, $max];
            } else {
                $from = (int) $match[2];
                $to = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : ($step > 1 ? $max : $from);
            }

            if ($step < 1 || $from < $min || $to > $max || $from > $to) {
                throw new InvalidArgumentException('Campo ' . $label . ' fora de ' . $min . '-' . $max . ' ou passo invalido: "' . $item . '".');
            }

            for ($value = $from; $value <= $to; $value += $step) {
                $values[$value] = true;
            }
        }

        return $values;
    }
}
