<?php

namespace App\Cache;

use App\Database\Database;

/**
 * Cache na tabela `cache` (migration 006). O SQL comum fica aqui; add() e
 * increment() mudam por banco, porque precisam tratar a linha expirada como
 * inexistente na mesma instrucao.
 */
abstract class DatabaseCacheStore implements CacheStore
{
    public function __construct(protected readonly Database $database)
    {
    }

    public function database(): Database
    {
        return $this->database;
    }

    public function get(string $key): ?string
    {
        $row = $this->database->fetch(
            'SELECT value FROM cache WHERE cache_key = :key AND (expires_at IS NULL OR expires_at > ' . $this->database->dialect()->utcNow() . ')',
            ['key' => $key]
        );

        return $row === null ? null : (string) $row['value'];
    }

    public function put(string $key, string $encodedValue, ?int $seconds): void
    {
        $upsert = $this->database->dialect()->upsert(
            'cache',
            ['cache_key' => $key, 'value' => $encodedValue, 'expires_at' => self::expiresAt($seconds)],
            ['cache_key'],
            ['value', 'expires_at']
        );

        $this->database->execute($upsert['sql'], $upsert['params']);
    }

    public function forget(string $key): bool
    {
        return $this->database->query('DELETE FROM cache WHERE cache_key = :key', ['key' => $key])->rowCount() > 0;
    }

    public function pruneExpired(): int
    {
        return $this->database->query(
            'DELETE FROM cache WHERE expires_at IS NOT NULL AND expires_at <= ' . $this->database->dialect()->utcNow()
        )->rowCount();
    }

    /** Instante UTC de expiracao no formato do banco; null = nunca. */
    protected static function expiresAt(?int $seconds): ?string
    {
        return $seconds === null ? null : gmdate('Y-m-d H:i:s', time() + $seconds);
    }
}
