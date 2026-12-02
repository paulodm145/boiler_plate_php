<?php

namespace App\Lock;

use App\Core\Config;
use App\Database\Database;
use InvalidArgumentException;
use RuntimeException;

/**
 * Escolhe e guarda o LockProvider pelo config('lock.driver'): `database`
 * (Postgres ou MySQL, pelo driver da conexao) ou, no futuro, `redis`.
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
            throw new RuntimeException('Driver redis ainda nao implementado para lock.');
        }

        if ($driver !== 'database') {
            throw new InvalidArgumentException('Driver de lock desconhecido: "' . $driver . '" (use database).');
        }

        $database = $this->database ?? Database::shared();

        return $database->driver() === 'pgsql'
            ? new PostgresLockProvider($database)
            : new MySqlLockProvider($database);
    }
}
