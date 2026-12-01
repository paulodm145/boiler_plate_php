<?php

namespace App\Database;

/**
 * Drivers de banco suportados, com o rotulo mostrado ao usuario, a porta
 * padrao e a extensao PDO que cada um exige.
 */
final class Drivers
{
    public const SUPPORTED = [
        'mysql' => ['label' => 'MySQL', 'port' => '3306', 'extension' => 'pdo_mysql'],
        'pgsql' => ['label' => 'PostgreSQL', 'port' => '5432', 'extension' => 'pdo_pgsql'],
    ];

    public static function isSupported(string $driver): bool
    {
        return isset(self::SUPPORTED[$driver]);
    }
}
