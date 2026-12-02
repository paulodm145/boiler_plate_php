<?php

namespace App\Queue;

use App\Core\Config;
use App\Database\Connector;
use App\Database\Database;
use InvalidArgumentException;
use RuntimeException;

/** Escolhe e guarda o QueueDriver pelo config('queue.driver') e o repositorio de falhos. */
final class QueueManager
{
    private ?QueueDriver $driver = null;
    private ?FailedJobRepository $failedJobs = null;

    public function __construct(private ?Database $database = null)
    {
    }

    public function driver(): QueueDriver
    {
        return $this->driver ??= $this->create((string) Config::get('queue.driver', 'database'));
    }

    /**
     * Espera do worker com a fila vazia: LISTEN numa conexao propria no
     * Postgres, polling com backoff no MySQL.
     */
    public function waiter(): QueueWaiter
    {
        $driver = $this->driver();

        if ($driver instanceof PostgresQueueDriver) {
            $config = (array) Config::get('database', []);
            $connection = (array) (($config['connections'] ?? [])[(string) ($config['default'] ?? '')] ?? []);

            if (($connection['driver'] ?? '') === 'pgsql' && $this->database === null) {
                return new PostgresListenWaiter(Connector::connect($connection));
            }

            return new PostgresListenWaiter($driver->database()->pdo());
        }

        return new PollingWaiter();
    }

    public function failedJobs(): FailedJobRepository
    {
        return $this->failedJobs ??= new FailedJobRepository($this->database ?? Database::shared());
    }

    /** Troca driver e repositorio de falhos (testes). */
    public function use(?QueueDriver $driver, ?FailedJobRepository $failedJobs = null): void
    {
        $this->driver = $driver;
        $this->failedJobs = $failedJobs;
    }

    private function create(string $driver): QueueDriver
    {
        if ($driver === 'redis') {
            throw new RuntimeException('Driver redis ainda nao implementado para queue.');
        }

        if ($driver !== 'database') {
            throw new InvalidArgumentException('Driver de fila desconhecido: "' . $driver . '" (use database).');
        }

        $database = $this->database ?? Database::shared();

        return $database->driver() === 'pgsql' ? new PostgresQueueDriver($database) : new MySqlQueueDriver($database);
    }
}
