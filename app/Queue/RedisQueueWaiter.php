<?php

namespace App\Queue;

use App\Redis\RedisConnection;
use Redis;

/**
 * Espera do worker com a fila no Redis: BLPOP nas listas queues:<fila>:notify
 * das filas atendidas, numa conexao so dele, ate o push sinalizar ou passar o
 * --sleep (em segundos inteiros, minimo 1). Job atrasado e pego no fim do tempo, quando a reserva os migra.
 */
final class RedisQueueWaiter implements QueueWaiter
{
    public function __construct(private readonly RedisConnection $redis)
    {
        // O BLPOP bloqueia ate o --sleep: sem limite de leitura no socket.
        $this->redis->client()->setOption(Redis::OPT_READ_TIMEOUT, -1);
    }

    public function wait(array $queues, int $milliseconds): void
    {
        $keys = array_map(fn ($queue): string => $this->redis->key('queues:' . $queue . ':notify'), array_values($queues));

        if ($keys === []) {
            usleep(max(1, $milliseconds) * 1000);

            return;
        }

        // Timeout inteiro em segundos (o phpredis recusa fracao em varias versoes): minimo 1 s.
        $this->redis->client()->blPop($keys, max(1, (int) ceil($milliseconds / 1000)));
    }

    public function reset(): void
    {
    }
}
