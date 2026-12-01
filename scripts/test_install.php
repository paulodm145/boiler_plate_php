<?php

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Env;
use App\Database\Database;

$rootPath = dirname(__DIR__);

require_once $rootPath . '/app/Core/Autoloader.php';

$autoloader = new Autoloader($rootPath . '/app');
$autoloader->register();
require_once $rootPath . '/app/functions.php';

Env::load($rootPath . '/.env');

// Varios testes renderizam views que chamam Auth::start(). Iniciada aqui,
// antes de qualquer saida, a sessao nao gera "headers already sent" no CLI.
ini_set('session.use_cookies', '0');
ini_set('session.save_path', sys_get_temp_dir());
session_start();

$GLOBALS['test_failures'] = 0;
$GLOBALS['test_count'] = 0;
$GLOBALS['test_temp_dirs'] = [];

function it(string $name, callable $body): void
{
    $GLOBALS['test_count']++;

    try {
        $body();
        echo "  \033[32m✓\033[0m {$name}\n";
    } catch (Throwable $error) {
        $GLOBALS['test_failures']++;
        echo "  \033[31m✗\033[0m {$name}\n";
        echo "      " . $error->getMessage() . "\n";
        echo "      " . $error->getFile() . ':' . $error->getLine() . "\n";
    }
}

function assertSame($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ' — ' : '')
            . 'esperado ' . var_export($expected, true)
            . ', recebido ' . var_export($actual, true)
        );
    }
}

function assertTrue($value, string $message = ''): void
{
    assertSame(true, $value, $message);
}

function assertFalse($value, string $message = ''): void
{
    assertSame(false, $value, $message);
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    if (strpos($haystack, $needle) === false) {
        throw new RuntimeException(
            ($message !== '' ? $message . ' — ' : '')
            . 'esperado encontrar ' . var_export($needle, true)
            . ' em ' . var_export($haystack, true)
        );
    }
}

function assertThrows(callable $body, string $message = ''): void
{
    try {
        $body();
    } catch (Throwable $error) {
        return;
    }

    throw new RuntimeException(
        ($message !== '' ? $message . ' — ' : '') . 'esperava uma excecao, nada foi lancado'
    );
}

function tempDir(): string
{
    $path = sys_get_temp_dir() . '/prb_admin_php_test_' . bin2hex(random_bytes(6));
    mkdir($path, 0777, true);
    $GLOBALS['test_temp_dirs'][] = $path;

    return $path;
}

function removeDir(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $full = $path . '/' . $entry;
        is_dir($full) ? removeDir($full) : unlink($full);
    }

    rmdir($path);
}

function testDatabaseName(): string
{
    return getenv('TEST_DB_DATABASE') ?: 'app_test';
}

function testDatabase(): Database
{
    $name = testDatabaseName();

    if (in_array($name, ['app', 'db', Env::get('DB_DATABASE')], true)) {
        fwrite(STDERR, "RECUSADO: os testes nao podem rodar contra o banco {$name}.\n");
        exit(1);
    }

    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            Env::get('DB_HOST', '127.0.0.1'),
            Env::get('DB_PORT', '3306'),
            $name,
            Env::get('DB_CHARSET', 'utf8mb4')
        ),
        Env::get('DB_USERNAME', 'root'),
        Env::get('DB_PASSWORD', ''),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // O usuario do banco nao tem CREATE DATABASE neste ambiente, entao o schema
    // e reaproveitado e esvaziado a cada chamada.
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    return new Database($pdo);
}

require_once __DIR__ . '/tests/env_writer_test.php';
require_once __DIR__ . '/tests/migrator_test.php';
require_once __DIR__ . '/tests/install_state_test.php';
require_once __DIR__ . '/tests/user_password_test.php';
require_once __DIR__ . '/tests/requirements_test.php';
require_once __DIR__ . '/tests/router_middleware_test.php';
require_once __DIR__ . '/tests/router_rest_test.php';
require_once __DIR__ . '/tests/api_test.php';
require_once __DIR__ . '/tests/model_test.php';
require_once __DIR__ . '/tests/asset_test.php';
require_once __DIR__ . '/tests/icon_test.php';
require_once __DIR__ . '/tests/database_test.php';
require_once __DIR__ . '/tests/dialect_test.php';
require_once __DIR__ . '/tests/rate_limiter_test.php';
require_once __DIR__ . '/tests/admin_auth_throttle_test.php';
require_once __DIR__ . '/tests/setting_repository_test.php';
require_once __DIR__ . '/tests/mailer_test.php';
require_once __DIR__ . '/tests/mail_test.php';
require_once __DIR__ . '/tests/password_reset_repository_test.php';
require_once __DIR__ . '/tests/admin_password_reset_test.php';
require_once __DIR__ . '/tests/password_reset_service_test.php';
require_once __DIR__ . '/tests/settings_service_test.php';
require_once __DIR__ . '/tests/uploaded_files_test.php';
require_once __DIR__ . '/tests/storage_test.php';
require_once __DIR__ . '/tests/file_response_test.php';
require_once __DIR__ . '/tests/csv_export_test.php';
require_once __DIR__ . '/tests/pdf_export_test.php';
require_once __DIR__ . '/tests/xlsx_export_test.php';
require_once __DIR__ . '/tests/csrf_test.php';
require_once __DIR__ . '/tests/csrf_forms_test.php';
require_once __DIR__ . '/tests/log_path_test.php';
require_once __DIR__ . '/tests/logger_test.php';
require_once __DIR__ . '/tests/error_handler_test.php';
require_once __DIR__ . '/tests/security_headers_test.php';
require_once __DIR__ . '/tests/csp_test.php';
require_once __DIR__ . '/tests/redirect_test.php';
require_once __DIR__ . '/tests/design_system_test.php';
require_once __DIR__ . '/tests/ascii_identifiers_test.php';
require_once __DIR__ . '/tests/service_result_test.php';
require_once __DIR__ . '/tests/database_transaction_test.php';
require_once __DIR__ . '/tests/validator_test.php';
require_once __DIR__ . '/tests/form_request_test.php';
require_once __DIR__ . '/tests/pagination_test.php';
require_once __DIR__ . '/tests/user_service_test.php';
require_once __DIR__ . '/tests/user_requests_test.php';
require_once __DIR__ . '/tests/api_users_test.php';

foreach ($GLOBALS['test_temp_dirs'] as $dir) {
    removeDir($dir);
}

echo "\n{$GLOBALS['test_count']} testes, {$GLOBALS['test_failures']} falhas\n";

exit($GLOBALS['test_failures'] > 0 ? 1 : 0);
