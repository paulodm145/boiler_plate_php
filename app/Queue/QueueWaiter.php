<?php

namespace App\Queue;

/** Espera de trabalho do worker com a fila vazia (spec de drivers). */
interface QueueWaiter
{
    /** Bloqueia ate chegar trabalho ou passar o tempo. */
    public function wait(array $queues, int $milliseconds): void;

    /** O worker acabou de processar um job (o polling volta a ser rapido). */
    public function reset(): void;
}
