<?php

declare(strict_types=1);

/*
 * Checagem da instalacao para filas, cache, agendador e busca, no CLI (o que
 * o instalador web nao enxerga). Rode com o mesmo usuario do worker:
 *
 *     sudo -u www-data php scripts/doctor.php
 *
 * Sai com 1 se alguma checagem falhar.
 */

use App\Core\Config;
use App\Core\Doctor;
use App\Database\Database;
use App\Redis\RedisConnection;

$rootPath = require __DIR__ . '/bootstrap.php';

$checks = [Doctor::cliExtensions(get_loaded_extensions())];
$drivers = [
    'cache' => (string) Config::get('cache.driver', 'database'),
    'queue' => (string) Config::get('queue.driver', 'database'),
    'lock' => (string) Config::get('lock.driver', 'database'),
];
$redisError = null;

if (extension_loaded('redis')) {
    foreach (array_keys(array_filter($drivers, static fn (string $driver): bool => $driver === 'redis')) as $use) {
        try {
            RedisConnection::make($use)->client()->ping();
        } catch (Throwable $error) {
            $redisError = $error->getMessage();
            break;
        }
    }
}

$checks[] = Doctor::drivers($drivers, extension_loaded('redis'), $redisError);
$checks[] = Doctor::writable($rootPath . '/storage/logs', 'storage/logs');
$checks[] = Doctor::writable($rootPath . '/storage/uploads', 'storage/uploads');
$checks[] = Doctor::filesystems((string) Config::get('filesystems.default', 'local'), (array) Config::get('filesystems.disks', []), get_loaded_extensions());

try {
    $database = Database::shared();
    $driver = $database->driver();
    $version = (string) $database->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

    if ($driver === 'mysql') {
        // O ATTR_SERVER_VERSION do MariaDB pode vir com prefixo "5.5.5-"; VERSION() traz o nome.
        $version = (string) ($database->fetch('SELECT VERSION() AS v')['v'] ?? $version);
    }

    $checks[] = Doctor::databaseVersion($driver, $version);
    $tables = array_map('strval', $database->pdo()->query($database->dialect()->listTables())->fetchAll(PDO::FETCH_COLUMN));
    $checks[] = Doctor::tables($tables);

    if ($driver === 'pgsql') {
        $checks[] = Doctor::postgresExtensions(array_map(
            static fn (array $row): string => (string) $row['extname'],
            $database->fetchAll('SELECT extname FROM pg_extension')
        ));
    }
} catch (Throwable $error) {
    $checks[] = ['label' => 'Conexao com o banco', 'ok' => false, 'detail' => $error->getMessage()];
}

$failed = 0;

foreach ($checks as $check) {
    $failed += $check['ok'] ? 0 : 1;
    echo ($check['ok'] ? '[ok]    ' : '[falha] ') . $check['label'] . ': ' . $check['detail'] . "\n";
}

echo $failed === 0 ? "Tudo certo.\n" : $failed . " checagem(ns) falharam.\n";

exit($failed === 0 ? 0 : 1);
