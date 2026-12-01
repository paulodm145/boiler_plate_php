<?php

declare(strict_types=1);

use App\Controllers\InstallController;
use App\Core\Env;

echo "\nInstalador: banco de dados\n";

function installDatabaseForm(array $overrides = []): array
{
    return $overrides + [
        'APP_NAME' => 'Teste',
        'APP_URL' => 'http://localhost',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'app_test',
        'DB_USERNAME' => 'user',
        'DB_PASSWORD' => 'password',
    ];
}

it('normaliza os campos do banco com trim e guarda o driver como veio', function (): void {
    $values = InstallController::databaseValues(installDatabaseForm(['DB_CONNECTION' => ' pgsql ', 'DB_HOST' => ' db ']));

    assertSame('pgsql', $values['DB_CONNECTION']);
    assertSame('db', $values['DB_HOST']);
    assertSame('', InstallController::databaseValues([])['DB_CONNECTION']);
});

it('recusa driver fora da lista', function (): void {
    $error = InstallController::databaseError(InstallController::databaseValues(installDatabaseForm(['DB_CONNECTION' => 'sqlite'])));

    assertContains('MySQL ou PostgreSQL', (string) $error);
});

it('recusa porta com letras', function (): void {
    $error = InstallController::databaseError(InstallController::databaseValues(installDatabaseForm(['DB_PORT' => '33a6'])));

    assertSame('A porta do banco de dados deve conter apenas digitos.', $error);
});

it('conecta pelo driver escolhido', function (): void {
    $driver = getenv('TEST_DB_CONNECTION') ?: 'mysql';
    $setting = static fn (string $test, string $fallback, string $default): string
        => getenv($test) ?: (string) Env::get($fallback, $default);

    $values = InstallController::databaseValues(installDatabaseForm([
        'DB_CONNECTION' => $driver,
        'DB_HOST' => $setting('TEST_DB_HOST', 'DB_HOST', '127.0.0.1'),
        'DB_PORT' => $setting('TEST_DB_PORT', 'DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
        'DB_DATABASE' => testDatabaseName(),
        'DB_USERNAME' => $setting('TEST_DB_USERNAME', 'DB_USERNAME', 'root'),
        'DB_PASSWORD' => $setting('TEST_DB_PASSWORD', 'DB_PASSWORD', ''),
    ]));

    assertSame(null, InstallController::databaseError($values));
});

it('mensagem de falha nao contem a senha', function (): void {
    $error = InstallController::databaseError(InstallController::databaseValues(installDatabaseForm([
        'DB_PORT' => '1',
        'DB_PASSWORD' => 'S3nh@-Secreta',
    ])));

    assertTrue($error !== null, 'a conexao na porta 1 deveria falhar');
    assertFalse(str_contains((string) $error, 'S3nh@-Secreta'), 'a senha apareceu na mensagem: ' . $error);
});

it('acesso negado no banco real nao vaza a senha na mensagem', function (): void {
    $driver = getenv('TEST_DB_CONNECTION') ?: 'mysql';
    $setting = static fn (string $test, string $fallback, string $default): string
        => getenv($test) ?: (string) Env::get($fallback, $default);

    $error = InstallController::databaseError(InstallController::databaseValues(installDatabaseForm([
        'DB_CONNECTION' => $driver,
        'DB_HOST' => $setting('TEST_DB_HOST', 'DB_HOST', '127.0.0.1'),
        'DB_PORT' => $setting('TEST_DB_PORT', 'DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
        'DB_DATABASE' => testDatabaseName(),
        'DB_USERNAME' => $setting('TEST_DB_USERNAME', 'DB_USERNAME', 'root'),
        'DB_PASSWORD' => 'S3nh@-Secreta',
    ])));

    assertContains('Falha ao conectar', (string) $error);
    assertFalse(str_contains((string) $error, 'S3nh@-Secreta'), 'a senha apareceu na mensagem: ' . $error);
});
