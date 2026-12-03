<?php

namespace App\Cache;

use App\Core\Config;
use App\Database\Database;
use App\Redis\RedisConnection;
use InvalidArgumentException;

/** Escolhe e guarda o CacheStore pelo config('cache.driver'): `database` (tabela cache) ou `redis`. */
final class CacheManager
{
    private ?CacheStore $store = null;

    public function __construct(private ?Database $database = null)
    {
    }

    public function store(): CacheStore
    {
        return $this->store ??= $this->create((string) Config::get('cache.driver', 'database'));
    }

    /** Troca o store (testes). */
    public function setStore(?CacheStore $store): void
    {
        $this->store = $store;
    }

    private function create(string $driver): CacheStore
    {
        if ($driver === 'redis') {
            return new RedisCacheStore(RedisConnection::for('cache'));
        }

        if ($driver !== 'database') {
            throw new InvalidArgumentException('Driver de cache desconhecido: "' . $driver . '" (use database ou redis).');
        }

        $database = $this->database ?? Database::shared();

        return $database->driver() === 'pgsql' ? new PostgresCacheStore($database) : new MySqlCacheStore($database);
    }
}
