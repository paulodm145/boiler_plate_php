<?php

namespace App\Lock;

use App\Core\Config;
use App\Database\Database;
use App\Redis\RedisConnection;
use InvalidArgumentException;

/**
 * Escolhe e guarda o LockProvider pelo config('lock.driver'): `database`
 * (Postgres ou MySQL, pelo driver da conexao) ou `redis`.
 */
final class LockManager
{
    private ?LockProvider $provider = null;

    public function __construct(private ?Database $database = null)
    {
    }

    public function provider(): LockProvider
    {
        return $this->provider ??= $this->create((string) Config::get('lock.driver', 'database'));
    }

    /** Troca o provider (testes). */
    public function setProvider(?LockProvider $provider): void
    {
        $this->provider = $provider;
    }

    private function create(string $driver): LockProvider
    {
        if ($driver === 'redis') {
            return new RedisLockProvider(RedisConnection::for('lock'));
        }

        if ($driver !== 'database') {
            throw new InvalidArgumentException('Driver de lock desconhecido: "' . $driver . '" (use database ou redis).');
        }

        $database = $this->database ?? Database::shared();

        return $database->driver() === 'pgsql'
            ? new PostgresLockProvider($database)
            : new MySqlLockProvider($database);
    }
}
