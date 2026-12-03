<?php

namespace App\Core;

/**
 * Checagens do scripts/doctor.php: o que o instalador web nao enxerga (CLI,
 * versao do banco, extensoes do Postgres, tabelas da fila). Funcoes puras:
 * recebem os fatos e devolvem ['label', 'ok', 'detail']; o script coleta e imprime.
 */
final class Doctor
{
    private function __construct()
    {
    }

    /** SKIP LOCKED: MySQL 8.0.1+, MariaDB 10.6+; Postgres 13+ (gen_random_uuid, extensoes trusted). */
    public static function databaseVersion(string $driver, string $version): array
    {
        preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $version, $match);
        $number = isset($match[1]) ? sprintf('%d.%d.%d', $match[1], $match[2], $match[3] ?? 0) : '0.0.0';

        if ($driver === 'pgsql') {
            $minimum = '13.0.0';
            $label = 'PostgreSQL 13 ou superior';
        } elseif (stripos($version, 'mariadb') !== false) {
            $minimum = '10.6.0';
            $label = 'MariaDB 10.6 ou superior (SKIP LOCKED)';
        } else {
            $minimum = '8.0.1';
            $label = 'MySQL 8.0.1 ou superior (SKIP LOCKED)';
        }

        $ok = version_compare($number, $minimum, '>=');

        return self::result($label, $ok, $ok
            ? 'Versao ' . $version . '.'
            : 'Versao ' . $version . ': a fila usa SELECT ... FOR UPDATE SKIP LOCKED, que esta versao nao tem.');
    }

    /** @param list<string> $installed nomes de pg_extension */
    public static function postgresExtensions(array $installed): array
    {
        $missing = array_values(array_diff(['unaccent', 'pg_trgm'], $installed));

        return self::result('Extensoes unaccent e pg_trgm (busca)', $missing === [], $missing === []
            ? 'Instaladas.'
            : 'Faltando: ' . implode(', ', $missing) . '. Rode php scripts/migrate.php ou, com um usuario que possa: '
                . implode(' ', array_map(static fn (string $name): string => 'CREATE EXTENSION ' . $name . ' SCHEMA public;', $missing)));
    }

    /** @param list<string> $tables tabelas existentes */
    public static function tables(array $tables): array
    {
        $missing = array_values(array_diff(['cache', 'jobs', 'failed_jobs'], $tables));

        return self::result('Tabelas cache, jobs e failed_jobs', $missing === [], $missing === []
            ? 'Criadas.'
            : 'Faltando: ' . implode(', ', $missing) . '. Rode php scripts/migrate.php.');
    }

    /** @param list<string> $extensions extensoes carregadas no PHP do CLI */
    public static function cliExtensions(array $extensions): array
    {
        $missing = array_values(array_diff(['pcntl', 'posix'], $extensions));

        return self::result('Extensoes pcntl e posix no PHP do CLI (worker)', $missing === [], $missing === []
            ? 'Disponiveis.'
            : 'Faltando: ' . implode(', ', $missing) . '. Sem elas o worker nao encerra com seguranca nem aplica o timeout dos jobs.');
    }

    public static function writable(string $path, string $label): array
    {
        $ok = is_dir($path) && is_writable($path);

        return self::result($label . ' gravavel pelo usuario ' . self::currentUser(), $ok, $ok
            ? 'OK.'
            : $path . ' nao existe ou nao e gravavel por este usuario; rode o doctor com o usuario do worker.');
    }

    /** @param array<string, string> $drivers recurso => driver configurado */
    public static function drivers(array $drivers): array
    {
        $redis = array_keys(array_filter($drivers, static fn (string $driver): bool => $driver !== 'database'));

        return self::result('Drivers de cache, fila e lock', $redis === [], $redis === []
            ? 'Todos no banco.'
            : 'Ainda nao implementado: ' . implode(', ', array_map(static fn (string $name): string => strtoupper($name) . '_DRIVER=' . $drivers[$name], $redis)) . '. Use database.');
    }

    /**
     * Disco padrao existe e os discos remotos configurados (com bucket ou pasta)
     * tem as extensoes de que precisam. Acesso de verdade: scripts/storage-check.php.
     *
     * @param array<string, array<string, mixed>> $disks config('filesystems.disks')
     * @param list<string> $extensions
     */
    public static function filesystems(string $default, array $disks, array $extensions): array
    {
        $remote = [];
        $needed = [];

        foreach ($disks as $name => $disk) {
            $driver = (string) ($disk['driver'] ?? '');

            if ($driver === 's3' && trim((string) ($disk['bucket'] ?? '')) !== '') {
                $remote[] = $name;
                array_push($needed, 'curl', 'SimpleXML');
            } elseif ($driver === 'google' && trim((string) ($disk['folder_id'] ?? '')) !== '') {
                $remote[] = $name;
                array_push($needed, 'curl', 'openssl');
            }
        }

        if (!isset($disks[$default])) {
            return self::result('Discos de arquivos', false, 'FILESYSTEM_DISK=' . $default . ' nao esta em config/filesystems.php.');
        }

        $missing = array_values(array_diff(array_unique($needed), $extensions));

        if ($missing !== []) {
            return self::result('Discos de arquivos', false, 'Faltando para ' . implode(', ', $remote) . ': ' . implode(', ', $missing) . '.');
        }

        return self::result('Discos de arquivos', true, 'Padrao: ' . $default . '.' . ($remote === []
            ? ''
            : ' Remotos configurados: ' . implode(', ', $remote) . ' (teste o acesso com scripts/storage-check.php).'));
    }

    private static function currentUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());

            if (is_array($info)) {
                return (string) $info['name'];
            }
        }

        return (string) get_current_user();
    }

    private static function result(string $label, bool $ok, string $detail): array
    {
        return ['label' => $label, 'ok' => $ok, 'detail' => $detail];
    }
}
