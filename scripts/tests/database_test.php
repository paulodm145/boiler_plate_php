<?php

declare(strict_types=1);

use App\Database\Connector;
use App\Database\Database;

echo "\nDatabase\n";

/** Roda $body e devolve a mensagem da excecao lancada (falha se nada for lancado). */
function databaseExceptionMessage(callable $body): string
{
    try {
        $body();
    } catch (Throwable $error) {
        return $error->getMessage();
    }

    throw new RuntimeException('esperava uma excecao, nada foi lancado');
}

it('shared() devolve sempre a mesma instancia dentro do processo', function (): void {
    assertTrue(Database::shared() === Database::shared());
});

it('connection() sem nome devolve a default e a mesma instancia', function (): void {
    try {
        Database::useConfig(['default' => 'a', 'connections' => ['a' => ['driver' => 'mysql']]]);
        Database::setConnection('a', testDatabase());

        assertTrue(Database::connection() === Database::connection('a'));
        assertTrue(Database::connection() === Database::connection());
        assertTrue(Database::shared() === Database::connection('a'));
    } finally {
        Database::useConfig(null);
        Database::reset();
    }
});

it('default vazia ou inexistente cai na primeira conexao do array', function (): void {
    try {
        foreach (['', 'nao_existe'] as $default) {
            Database::useConfig([
                'default' => $default,
                'connections' => ['x' => ['driver' => 'mysql'], 'y' => ['driver' => 'mysql']],
            ]);
            $database = testDatabase();
            Database::setConnection('x', $database);
            Database::setConnection('y', new Database($database->pdo()));

            assertTrue(Database::connection() === Database::connection('x'), "default '{$default}'");
            Database::reset();
        }
    } finally {
        Database::useConfig(null);
        Database::reset();
    }
});

it('conexao inexistente lanca excecao com o nome', function (): void {
    try {
        Database::useConfig(['default' => 'mysql', 'connections' => ['mysql' => ['driver' => 'mysql']]]);

        $message = databaseExceptionMessage(fn () => Database::connection('legado'));

        assertContains('legado', $message);
        assertContains('config/database.php', $message);
    } finally {
        Database::useConfig(null);
        Database::reset();
    }
});

it('driver desconhecido lanca excecao clara', function (): void {
    $message = databaseExceptionMessage(fn () => Connector::connect([
        'driver' => 'sqlite',
        'host' => '127.0.0.1',
        'port' => '1',
        'database' => 'd',
        'username' => 'u',
        'password' => 'p',
    ]));

    assertContains('sqlite', $message);
    assertContains('mysql ou pgsql', $message);
});

it('falha de conexao nao vaza a senha', function (): void {
    $message = databaseExceptionMessage(fn () => Connector::connect([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => '1',
        'database' => 'd',
        'username' => 'u',
        'password' => 'S3nh@-Secreta',
        'charset' => 'utf8mb4',
    ]));

    assertTrue(!str_contains($message, 'S3nh@-Secreta'), $message);
});

it('acesso negado no banco real nao vaza a senha', function (): void {
    $driver = getenv('TEST_DB_CONNECTION') ?: 'mysql';
    $setting = static fn (string $test, string $fallback, string $default): string
        => getenv($test) ?: (string) \App\Core\Env::get($fallback, $default);

    $message = databaseExceptionMessage(fn () => Connector::connect([
        'driver' => $driver,
        'host' => $setting('TEST_DB_HOST', 'DB_HOST', '127.0.0.1'),
        'port' => $setting('TEST_DB_PORT', 'DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
        'database' => testDatabaseName(),
        'username' => $setting('TEST_DB_USERNAME', 'DB_USERNAME', 'root'),
        'password' => 'S3nh@-Secreta',
        'charset' => 'utf8mb4',
    ]));

    assertContains('Falha ao conectar', $message);
    assertTrue(!str_contains($message, 'S3nh@-Secreta'), $message);
});

it('dsn do mysql e do pgsql', function (): void {
    assertSame('mysql:host=h;port=3306;dbname=d;charset=utf8mb4', Connector::dsn([
        'driver' => 'mysql',
        'host' => 'h',
        'port' => '3306',
        'database' => 'd',
        'charset' => 'utf8mb4',
    ]));
    assertSame('pgsql:host=h;port=5432;dbname=d', Connector::dsn([
        'driver' => 'pgsql',
        'host' => 'h',
        'port' => '5432',
        'database' => 'd',
        'schema' => 'public',
    ]));
});

it('driver() vem do PDO quando nao informado', function (): void {
    $db = testDatabase();

    assertSame(getenv('TEST_DB_CONNECTION') ?: 'mysql', (new Database($db->pdo()))->driver());
});
