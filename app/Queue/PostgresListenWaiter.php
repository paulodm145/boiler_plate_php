<?php

namespace App\Queue;

use PDO;

/**
 * Espera com LISTEN jobs numa conexao so dela (o trigger da tabela jobs faz
 * NOTIFY no commit). pgsqlGetNotify() bloqueia ate a notificacao ou o tempo:
 * e espera e polling de seguranca ao mesmo tempo. Nao funciona atras do
 * PgBouncer em modo transaction.
 */
final class PostgresListenWaiter implements QueueWaiter
{
    private bool $listening = false;

    public function __construct(private readonly PDO $connection)
    {
    }

    public function wait(array $queues, int $milliseconds): void
    {
        if (!$this->listening) {
            $this->connection->exec('LISTEN jobs');
            $this->listening = true;
        }

        $this->connection->pgsqlGetNotify(PDO::FETCH_ASSOC, max(1, $milliseconds));

        // Varias inserções de uma vez geram varias notificacoes: esvazia as pendentes.
        while ($this->connection->pgsqlGetNotify(PDO::FETCH_ASSOC, 0) !== false) {
        }
    }

    public function reset(): void
    {
    }
}
