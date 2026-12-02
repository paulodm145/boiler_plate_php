<?php

declare(strict_types=1);

use App\Scheduling\CronExpression;

echo "\nCronExpression\n";

function cronAt(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

it('* casa sempre; minuto e hora fixos', function (): void {
    assertTrue((new CronExpression('* * * * *'))->isDue(cronAt('2026-12-02 13:47')));
    assertTrue((new CronExpression('10 3 * * *'))->isDue(cronAt('2026-12-02 03:10')));
    assertFalse((new CronExpression('10 3 * * *'))->isDue(cronAt('2026-12-02 03:11')));
});

it('passos, intervalos e listas', function (): void {
    $every15 = new CronExpression('*/15 * * * *');
    assertTrue($every15->isDue(cronAt('2026-12-02 10:45')));
    assertFalse($every15->isDue(cronAt('2026-12-02 10:46')));

    $business = new CronExpression('0 9-18/3 * * 1-5');
    assertTrue($business->isDue(cronAt('2026-12-02 12:00')), 'quarta 12h');
    assertFalse($business->isDue(cronAt('2026-12-02 13:00')), '13 nao esta no passo de 3 a partir de 9');
    assertFalse($business->isDue(cronAt('2026-12-05 12:00')), 'sabado');

    assertTrue((new CronExpression('1,15,30 * * * *'))->isDue(cronAt('2026-12-02 10:15')));
});

it('segunda as 7h e domingo como 0 ou 7', function (): void {
    assertTrue((new CronExpression('0 7 * * 1'))->isDue(cronAt('2026-11-30 07:00')));
    assertFalse((new CronExpression('0 7 * * 1'))->isDue(cronAt('2026-12-01 07:00')));
    assertTrue((new CronExpression('0 0 * * 7'))->isDue(cronAt('2026-12-06 00:00')));
    assertTrue((new CronExpression('0 0 * * 0'))->isDue(cronAt('2026-12-06 00:00')));
});

it('dia do mes e dia da semana restritos juntos: basta um (regra do cron)', function (): void {
    $cron = new CronExpression('0 0 1 * 1');
    assertTrue($cron->isDue(cronAt('2026-12-01 00:00')), 'dia 1, terca');
    assertTrue($cron->isDue(cronAt('2026-12-07 00:00')), 'segunda, dia 7');
    assertFalse($cron->isDue(cronAt('2026-12-08 00:00')), 'terca, dia 8');
});

it('nextRunAfter atravessa virada de mes e de ano', function (): void {
    assertSame('2027-01-01 00:00', (new CronExpression('0 0 1 * *'))->nextRunAfter(cronAt('2026-12-02 13:47'))->format('Y-m-d H:i'));
    assertSame('2026-12-02 13:48', (new CronExpression('* * * * *'))->nextRunAfter(cronAt('2026-12-02 13:47:30'))->format('Y-m-d H:i'));
    assertSame('2027-02-28 12:00', (new CronExpression('0 12 28 2 *'))->nextRunAfter(cronAt('2026-03-01 00:00'))->format('Y-m-d H:i'));
});

it('expressao invalida lanca erro dizendo o campo', function (): void {
    foreach (['* * * *', '* * * * * *', '60 * * * *', '* 24 * * *', '*/0 * * * *', 'a * * * *', '5-1 * * * *', '* * 0 * *'] as $expression) {
        try {
            new CronExpression($expression);
            throw new RuntimeException('deveria ter lancado para ' . $expression);
        } catch (InvalidArgumentException $expected) {
        }
    }

    try {
        new CronExpression('* 24 * * *');
    } catch (InvalidArgumentException $exception) {
        assertContains('hora', $exception->getMessage());
    }
});
