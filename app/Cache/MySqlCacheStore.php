<?php

namespace App\Cache;

/**
 * Cache em InnoDB. Sem RETURNING: o increment le o valor na mesma transacao,
 * com a linha ainda travada pelo upsert. A coluna expires_at e atribuida por
 * ultimo no UPDATE, para as condicoes anteriores ainda verem o valor antigo.
 */
final class MySqlCacheStore extends DatabaseCacheStore
{
    private const EXPIRED = 'expires_at IS NOT NULL AND expires_at <= UTC_TIMESTAMP()';

    public function add(string $key, string $encodedValue, ?int $seconds): bool
    {
        $expiresAt = self::expiresAt($seconds);

        // Linhas afetadas: 1 inseriu, 2 trocou a vencida, 0 ja existia e valia.
        return $this->database->query(
            'INSERT INTO cache (cache_key, value, expires_at) VALUES (:key, :value, :expires_at)
             ON DUPLICATE KEY UPDATE
                value = IF(' . self::EXPIRED . ', :value2, value),
                expires_at = IF(' . self::EXPIRED . ', :expires_at2, expires_at)',
            ['key' => $key, 'value' => $encodedValue, 'expires_at' => $expiresAt, 'value2' => $encodedValue, 'expires_at2' => $expiresAt]
        )->rowCount() > 0;
    }

    public function increment(string $key, int $by): int
    {
        return $this->database->transaction(function () use ($key, $by): int {
            $this->database->execute(
                'INSERT INTO cache (cache_key, value, expires_at) VALUES (:key, :start, NULL)
                 ON DUPLICATE KEY UPDATE
                    value = IF(' . self::EXPIRED . ', :start2, CAST(CAST(value AS SIGNED) + :by AS CHAR)),
                    expires_at = IF(' . self::EXPIRED . ', NULL, expires_at)',
                ['key' => $key, 'start' => (string) $by, 'start2' => (string) $by, 'by' => $by]
            );

            $row = $this->database->fetch('SELECT value FROM cache WHERE cache_key = :key', ['key' => $key]);

            return (int) $row['value'];
        });
    }
}
