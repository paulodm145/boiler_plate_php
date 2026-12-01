<?php

namespace App\Core;

use App\Database\Database;
use DateTime;
use DateTimeZone;
use PDOException;

class RateLimiter
{
    private static $connection;

    public static function setConnection(Database $database): void
    {
        self::$connection = $database;
    }

    public static function connection(): Database
    {
        if (self::$connection === null) {
            self::$connection = Database::shared();
        }

        return self::$connection;
    }

    // Leitura pura, sem incrementar -- util pra checagens informativas
    // ("voce ja usou 4 de 5 tentativas") que nao devem contar como uma
    // tentativa. NAO use isto como porta de bloqueio check-then-act: entre
    // este SELECT e uma chamada de hit() feita depois pelo chamador, outra
    // requisicao concorrente pode passar pela mesma checagem antes de
    // qualquer uma das duas gravar sua tentativa, estourando o limite. Pra
    // bloquear de forma segura sob concorrencia, use o valor devolvido por
    // hit() (a escrita e a leitura da contagem acontecem atomicamente na
    // mesma linha: ON DUPLICATE KEY UPDATE + lock de linha do InnoDB no
    // MySQL, ON CONFLICT DO UPDATE + lock de linha no PostgreSQL).
    public static function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        $row = self::connection()->fetch(
            'SELECT attempts FROM rate_limits WHERE rate_key = :key AND expires_at >= '
                . self::connection()->dialect()->utcNow() . ' LIMIT 1',
            ['key' => $key]
        );

        return $row !== null && (int) $row['attempts'] >= $maxAttempts;
    }

    // Registra uma tentativa e devolve a contagem resultante -- o chamador
    // compara esse numero com o proprio limite pra decidir se bloqueia,
    // tudo derivado da mesma escrita atomica (ver o comentario em
    // tooManyAttempts() sobre por que isto, e nao um check separado, e a
    // forma segura de fechar a checagem+incremento sob concorrencia).
    public static function hit(string $key, int $decayMinutes): int
    {
        $expiry = gmdate('Y-m-d H:i:s', time() + $decayMinutes * 60);

        $driver = self::connection()->driver();
        $params = ['key' => $key, 'expiry' => $expiry];

        if ($driver !== 'pgsql') {
            // Prepares nativos: o MySQL precisa de um placeholder por ocorrencia.
            $params['expiry2'] = $expiry;
        }

        self::connection()->execute(self::hitSql($driver), $params);

        if (mt_rand(1, 50) === 1) {
            self::cleanupExpired();
        }

        $row = self::connection()->fetch(
            'SELECT attempts FROM rate_limits WHERE rate_key = :key LIMIT 1',
            ['key' => $key]
        );

        return $row === null ? 1 : (int) $row['attempts'];
    }

    // Upsert de hit(): uma janela expirada recomeca em 1 com o novo
    // expires_at; senao soma 1 e mantem o expires_at da janela.
    private static function hitSql(string $driver): string
    {
        if ($driver === 'pgsql') {
            return "INSERT INTO rate_limits (rate_key, attempts, expires_at)
             VALUES (:key, 1, :expiry)
             ON CONFLICT (rate_key) DO UPDATE SET
                attempts = CASE WHEN rate_limits.expires_at < (now() AT TIME ZONE 'utc') THEN 1 ELSE rate_limits.attempts + 1 END,
                expires_at = CASE WHEN rate_limits.expires_at < (now() AT TIME ZONE 'utc') THEN EXCLUDED.expires_at ELSE rate_limits.expires_at END";
        }

        return 'INSERT INTO rate_limits (rate_key, attempts, expires_at)
             VALUES (:key, 1, :expiry)
             ON DUPLICATE KEY UPDATE
                attempts = CASE WHEN expires_at < UTC_TIMESTAMP() THEN 1 ELSE attempts + 1 END,
                expires_at = CASE WHEN expires_at < UTC_TIMESTAMP() THEN :expiry2 ELSE expires_at END';
    }

    // Limpeza oportunista (~2% das chamadas de hit()) das linhas de
    // qualquer chave que ja expiraram, sem depender de cron. E manutencao,
    // nao parte da garantia de corretude do throttle: se falhar (lock wait,
    // erro transiente), a proxima chamada de hit() com sorte tenta de novo
    // -- nunca deve derrubar a tentativa de login que disparou o hit().
    private static function cleanupExpired(): void
    {
        try {
            self::connection()->execute(
                'DELETE FROM rate_limits WHERE expires_at < ' . self::connection()->dialect()->utcNow()
            );
        } catch (PDOException $exception) {
            return;
        }
    }

    public static function clear(string $key): void
    {
        self::connection()->execute('DELETE FROM rate_limits WHERE rate_key = :key', ['key' => $key]);
    }

    public static function availableInSeconds(string $key): int
    {
        $row = self::connection()->fetch(
            'SELECT expires_at FROM rate_limits WHERE rate_key = :key LIMIT 1',
            ['key' => $key]
        );

        if ($row === null) {
            return 0;
        }

        $expiresAt = new DateTime($row['expires_at'], new DateTimeZone('UTC'));
        $now = new DateTime('now', new DateTimeZone('UTC'));

        return max(0, $expiresAt->getTimestamp() - $now->getTimestamp());
    }
}
