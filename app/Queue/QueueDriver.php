<?php

namespace App\Queue;

/** Contrato do backend da fila (spec de drivers). Banco hoje; Redis depois. */
interface QueueDriver
{
    /** Grava o payload (JSON ja montado pela fachada) e devolve o id interno. */
    public function push(string $queue, string $payload, int $delaySeconds): string;

    /**
     * Reserva o proximo job da primeira fila com trabalho, na ordem recebida.
     * Pega tambem job com reserva vencida ha mais de $retryAfterSeconds (worker morto).
     */
    public function reserve(array $queues, int $retryAfterSeconds): ?ReservedJob;

    /** Job concluido: remove. */
    public function delete(ReservedJob $job): void;

    /** Devolve para a fila disponivel daqui a $delaySeconds. */
    public function release(ReservedJob $job, int $delaySeconds): void;

    /** Jobs na fila, reservados ou nao. */
    public function size(string $queue): int;
}
