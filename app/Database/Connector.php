<?php

namespace App\Database;

use PDO;
use PDOException;

/**
 * Abre um PDO a partir de um bloco de config/database.php. A senha nunca
 * aparece na mensagem de erro, e o DSN tambem nao.
 */
final class Connector
{
    /**
     * @param array{driver: string, host?: string, port?: string, database?: string, charset?: string, schema?: string} $config
     */
    public static function dsn(array $config): string
    {
        $driver = (string) ($config['driver'] ?? '');
        self::assertSupported($driver);

        $dsn = sprintf(
            '%s:host=%s;port=%s;dbname=%s',
            $driver,
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? Drivers::SUPPORTED[$driver]['port'],
            $config['database'] ?? ''
        );

        if ($driver === 'mysql') {
            $dsn .= ';charset=' . ($config['charset'] ?? 'utf8mb4');
        }

        return $dsn;
    }

    public static function connect(array $config): PDO
    {
        $driver = (string) ($config['driver'] ?? '');
        self::assertSupported($driver);

        $extension = Drivers::SUPPORTED[$driver]['extension'];

        if (!extension_loaded($extension)) {
            throw new PDOException(
                'Extensao ' . $extension . ' nao esta habilitada no PHP; necessaria para o driver ' . $driver . '.'
            );
        }

        $password = (string) ($config['password'] ?? '');

        try {
            $pdo = new PDO(self::dsn($config), (string) ($config['username'] ?? ''), $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            if ($driver === 'pgsql') {
                $pdo->exec("SET TIME ZONE 'UTC'");
                $pdo->exec("SET client_encoding TO 'UTF8'");

                $schema = (string) ($config['schema'] ?? '');

                if ($schema !== '') {
                    $pdo->exec('SET search_path TO ' . self::quotePgsqlIdentifier($schema));
                }
            }

            return $pdo;
        } catch (PDOException $exception) {
            $message = $exception->getMessage();

            if ($password !== '') {
                $message = str_replace($password, '***', $message);
            }

            throw new PDOException('Falha ao conectar no banco (' . $driver . '): ' . $message, (int) $exception->getCode());
        }
    }

    private static function assertSupported(string $driver): void
    {
        if (!Drivers::isSupported($driver)) {
            throw new PDOException(
                'Driver de banco desconhecido: "' . $driver . '". Use mysql ou pgsql.'
            );
        }
    }

    private static function quotePgsqlIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
