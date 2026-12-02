<?php

declare(strict_types=1);

use App\Core\Doctor;

echo "\nDoctor\n";

it('versao do banco: SKIP LOCKED exige MySQL 8.0.1+, MariaDB 10.6+ e Postgres 13+', function (): void {
    assertFalse(Doctor::databaseVersion('mysql', '5.7.44')['ok']);
    assertTrue(Doctor::databaseVersion('mysql', '8.0.36')['ok']);
    assertFalse(Doctor::databaseVersion('mysql', '10.5.22-MariaDB')['ok']);
    assertTrue(Doctor::databaseVersion('mysql', '10.6.16-MariaDB-0ubuntu0.22.04.1')['ok']);
    assertTrue(Doctor::databaseVersion('mysql', '10.11.14-MariaDB-0ubuntu0.24.04.1')['ok']);
    assertFalse(Doctor::databaseVersion('pgsql', '12.18')['ok']);
    assertTrue(Doctor::databaseVersion('pgsql', '16.4 (Ubuntu 16.4-1)')['ok']);
    assertContains('SKIP LOCKED', Doctor::databaseVersion('mysql', '5.7.44')['detail']);
});

it('Postgres sem unaccent ou pg_trgm reprova com a instrucao CREATE EXTENSION', function (): void {
    $check = Doctor::postgresExtensions(['plpgsql', 'pg_trgm']);

    assertFalse($check['ok']);
    assertContains('CREATE EXTENSION unaccent', $check['detail']);
    assertTrue(Doctor::postgresExtensions(['plpgsql', 'pg_trgm', 'unaccent'])['ok']);
});

it('tabelas da fila e do cache ausentes reprovam pedindo o migrate', function (): void {
    $check = Doctor::tables(['users', 'settings', 'cache']);

    assertFalse($check['ok']);
    assertContains('jobs', $check['detail']);
    assertContains('php scripts/migrate.php', $check['detail']);
    assertTrue(Doctor::tables(['users', 'cache', 'jobs', 'failed_jobs'])['ok']);
});

it('extensoes do worker: pcntl e posix sao obrigatorias no CLI', function (): void {
    assertFalse(Doctor::cliExtensions(['pdo', 'posix'])['ok']);
    assertContains('pcntl', Doctor::cliExtensions(['pdo', 'posix'])['detail']);
    assertTrue(Doctor::cliExtensions(['pcntl', 'posix'])['ok']);
});

it('pasta de logs precisa ser gravavel pelo usuario do worker', function (): void {
    $dir = tempDir();
    assertTrue(Doctor::writable($dir, 'storage/logs')['ok']);
    assertFalse(Doctor::writable($dir . '/nao-existe', 'storage/logs')['ok']);
});

it('drivers redis configurados reprovam enquanto nao estao implementados', function (): void {
    assertTrue(Doctor::drivers(['cache' => 'database', 'queue' => 'database', 'lock' => 'database'])['ok']);

    $check = Doctor::drivers(['cache' => 'redis', 'queue' => 'database', 'lock' => 'database']);
    assertFalse($check['ok']);
    assertContains('CACHE_DRIVER', $check['detail']);
});
