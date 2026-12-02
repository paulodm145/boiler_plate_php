<?php

namespace App\Cache;

/** Cache em tabela UNLOGGED; add e increment numa instrucao so, com ON CONFLICT. */
final class PostgresCacheStore extends DatabaseCacheStore
{
    private const EXPIRED = "cache.expires_at IS NOT NULL AND cache.expires_at <= (now() AT TIME ZONE 'utc')";

    public function add(string $key, string $encodedValue, ?int $seconds): bool
    {
        // Com conflito, so troca se a linha existente venceu; senao nada e afetado.
        return $this->database->query(
            'INSERT INTO cache (cache_key, value, expires_at) VALUES (:key, :value, :expires_at)
             ON CONFLICT (cache_key) DO UPDATE SET value = EXCLUDED.value, expires_at = EXCLUDED.expires_at
             WHERE ' . self::EXPIRED,
            ['key' => $key, 'value' => $encodedValue, 'expires_at' => self::expiresAt($seconds)]
        )->rowCount() > 0;
    }

    public function increment(string $key, int $by): int
    {
        $row = $this->database->fetch(
            'INSERT INTO cache (cache_key, value, expires_at) VALUES (:key, :start, NULL)
             ON CONFLICT (cache_key) DO UPDATE SET
                value = CASE WHEN ' . self::EXPIRED . ' THEN EXCLUDED.value ELSE (CAST(cache.value AS BIGINT) + :by)::text END,
                expires_at = CASE WHEN ' . self::EXPIRED . ' THEN NULL ELSE cache.expires_at END
             RETURNING value',
            ['key' => $key, 'start' => (string) $by, 'by' => $by]
        );

        return (int) $row['value'];
    }
}
