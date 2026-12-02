<?php

declare(strict_types=1);

use App\Queue\QueueDriver;

/**
 * Casos que todo QueueDriver cumpre (banco hoje, Redis depois).
 * $makeDriver() devolve um driver sobre uma fila vazia; $makeSecond($first)
 * devolve outro driver no mesmo backend, numa sessao separada.
 * $inTransaction($driver, $fn) roda $fn com uma transacao aberta e desfaz no fim
 * (simula um worker que reservou e ainda nao fez commit).
 * $ageReservation($driver, $id, $seconds) envelhece a reserva do job.
 */
function queueDriverContract(string $label, callable $makeDriver, callable $makeSecond, callable $inTransaction, callable $ageReservation): void
{
    it("{$label}: push e reserve devolvem o payload, a fila e attempts = 1", function () use ($makeDriver): void {
        /** @var QueueDriver $driver */
        $driver = $makeDriver();
        $id = $driver->push('default', '{"a":1}', 0);
        $job = $driver->reserve(['default'], 90);

        assertSame($id, $job->id);
        assertSame('default', $job->queue);
        assertSame('{"a":1}', $job->payload);
        assertSame(1, $job->attempts);
        assertSame(null, $driver->reserve(['default'], 90), 'reservado nao sai de novo');
    });

    it("{$label}: ordem de chegada dentro da fila", function () use ($makeDriver): void {
        $driver = $makeDriver();
        $driver->push('default', '"1"', 0);
        $driver->push('default', '"2"', 0);

        assertSame('"1"', $driver->reserve(['default'], 90)->payload);
        assertSame('"2"', $driver->reserve(['default'], 90)->payload);
    });

    it("{$label}: filas na ordem recebida dao prioridade", function () use ($makeDriver): void {
        $driver = $makeDriver();
        $driver->push('low', '"baixa"', 0);
        $driver->push('high', '"alta"', 0);

        assertSame('"alta"', $driver->reserve(['high', 'low'], 90)->payload);
        assertSame('"baixa"', $driver->reserve(['high', 'low'], 90)->payload);
        assertSame(null, $driver->reserve(['high', 'low'], 90));
    });

    it("{$label}: delay deixa o job invisivel ate a hora", function () use ($makeDriver): void {
        $driver = $makeDriver();
        $driver->push('default', '"depois"', 60);

        assertSame(null, $driver->reserve(['default'], 90));
        assertSame(1, $driver->size('default'));
    });

    it("{$label}: delete remove e release devolve para a fila", function () use ($makeDriver): void {
        $driver = $makeDriver();
        $driver->push('default', '"x"', 0);
        $driver->push('default', '"y"', 0);

        $first = $driver->reserve(['default'], 90);
        $driver->delete($first);
        $second = $driver->reserve(['default'], 90);
        $driver->release($second, 0);

        $again = $driver->reserve(['default'], 90);
        assertSame('"y"', $again->payload);
        assertSame(2, $again->attempts, 'attempts conta cada reserva');
        assertSame(1, $driver->size('default'));
    });

    it("{$label}: release com delay so volta depois do delay", function () use ($makeDriver): void {
        $driver = $makeDriver();
        $driver->push('default', '"x"', 0);
        $driver->release($driver->reserve(['default'], 90), 60);

        assertSame(null, $driver->reserve(['default'], 90));
    });

    it("{$label}: reserva vencida volta a ser reservavel (worker morreu)", function () use ($makeDriver, $ageReservation): void {
        $driver = $makeDriver();
        $driver->push('default', '"x"', 0);
        $job = $driver->reserve(['default'], 90);
        $ageReservation($driver, $job->id, 200);

        $again = $driver->reserve(['default'], 90);
        assertSame($job->id, $again->id);
        assertSame(2, $again->attempts);
    });

    it("{$label}: dois workers ao mesmo tempo nunca pegam o mesmo job", function () use ($makeDriver, $makeSecond, $inTransaction): void {
        $first = $makeDriver();
        $second = $makeSecond($first);
        $first->push('default', '"1"', 0);
        $first->push('default', '"2"', 0);

        $inTransaction($first, function () use ($first, $second): void {
            $mine = $first->reserve(['default'], 90);
            $other = $second->reserve(['default'], 90);

            assertSame('"1"', $mine->payload);
            assertTrue($other !== null && $other->payload === '"2"', 'o segundo pega o outro job, nao o reservado');
        });
    });
}
