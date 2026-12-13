<?php

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Env;
use App\Database\Connector;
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

// Como em desenvolvimento: um N+1 nos testes vira erro (Model::preventLazyLoading).
App\Core\Model::preventLazyLoading();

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
    } finally {
        // Fixtures forcam a conexao dos models (Model::setConnection); sem isto ela
        // vazaria para o teste seguinte e passaria por cima do $connection do model.
        \App\Core\Model::forgetConnection();
    }
}

/** Espera exatamente esta classe de excecao (assertThrows aceita qualquer uma). */
function assertThrowsClass(string $class, callable $body, string $message = ''): void
{
    try {
        $body();
    } catch (Throwable $error) {
        assertSame($class, $error::class, $message);

        return;
    }

    throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . 'esperava ' . $class . ', nada foi lancado');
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

/** Sobe (uma vez) php -S com scripts/tests/fixtures/http_server.php para os testes do CurlTransport. */
function curlTestServerUrl(string $path): string
{
    static $port = null;

    if ($port === null) {
        $port = 18000 + random_int(0, 999);
        $command = sprintf('php -S 127.0.0.1:%d %s > /dev/null 2>&1 & echo $!', $port, escapeshellarg(__DIR__ . '/tests/fixtures/http_server.php'));
        $pid = (int) shell_exec($command);
        register_shutdown_function(static fn () => $pid > 0 && posix_kill($pid, 15));

        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100000);
        }
    }

    return 'http://127.0.0.1:' . $port . $path;
}

function curlTestServerAvailable(): bool
{
    if (!function_exists('curl_init') || !function_exists('shell_exec') || !function_exists('posix_kill')) {
        return false;
    }

    $parts = parse_url(curlTestServerUrl('/'));

    return @fsockopen('127.0.0.1', (int) $parts['port']) !== false;
}

/** Endpoint S3 compativel para os testes (MinIO no compose, moto_server local), ou null se nao responde. */
function s3TestEndpoint(): ?string
{
    static $endpoint = false;

    if ($endpoint === false) {
        $configured = rtrim((string) getenv('TEST_S3_ENDPOINT'), '/');
        $parts = $configured === '' ? false : parse_url($configured);
        $reachable = is_array($parts) && isset($parts['host'])
            && @fsockopen($parts['host'], (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 80)), $errno, $errstr, 1) !== false;
        $endpoint = $reachable ? $configured : null;
    }

    return $endpoint;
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

/**
 * Nova conexao com o banco de teste, sem apagar nada (para testes que precisam
 * de duas sessoes ao mesmo tempo, como locks, fila e SELECT ... FOR UPDATE).
 */
function testConnection(): Database
{
    $name = testDatabaseName();

    if (in_array($name, ['app', 'db', Env::get('DB_DATABASE')], true)) {
        fwrite(STDERR, "RECUSADO: os testes nao podem rodar contra o banco {$name}.\n");
        exit(1);
    }

    $driver = getenv('TEST_DB_CONNECTION') ?: 'mysql';
    $setting = static fn (string $test, string $fallback, string $default): string
        => getenv($test) ?: (string) Env::get($fallback, $default);

    $pdo = Connector::connect([
        'driver' => $driver,
        'host' => $setting('TEST_DB_HOST', 'DB_HOST', '127.0.0.1'),
        'port' => $setting('TEST_DB_PORT', 'DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
        'database' => $name,
        'username' => $setting('TEST_DB_USERNAME', 'DB_USERNAME', 'root'),
        'password' => $setting('TEST_DB_PASSWORD', 'DB_PASSWORD', ''),
        'charset' => (string) Env::get('DB_CHARSET', 'utf8mb4'),
    ]);

    return new Database($pdo, $driver);
}

function testDatabase(): Database
{
    $name = testDatabaseName();

    if (in_array($name, ['app', 'db', Env::get('DB_DATABASE')], true)) {
        fwrite(STDERR, "RECUSADO: os testes nao podem rodar contra o banco {$name}.\n");
        exit(1);
    }

    $database = testConnection();
    $driver = $database->driver();
    $pdo = $database->pdo();
    $dialect = $database->dialect();

    // O usuario do banco nao tem CREATE DATABASE neste ambiente, entao o schema
    // e reaproveitado e esvaziado a cada chamada.
    if ($driver === 'mysql') {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    }

    foreach ($pdo->query($dialect->listTables())->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec($dialect->dropTable((string) $table));
    }

    if ($driver === 'mysql') {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    return $database;
}

/**
 * Executa DDL/DML de fixture escrito em MySQL, traduzindo para PostgreSQL
 * quando o driver do teste e pgsql.
 */
function fixtureExec(Database $db, string $mysqlSql): void
{
    $sql = $db->driver() === 'pgsql' ? mysqlToPgsql($mysqlSql) : $mysqlSql;
    $db->pdo()->exec($sql);
}

/**
 * Executa uma migration real (pelo nome logico, ex. 006_create_cache_table.sql)
 * no arquivo do driver da conexao, para fixtures cujo DDL e justamente o que
 * muda entre os bancos (UNLOGGED, trigger, indice parcial).
 */
function runMigrationFixture(Database $db, string $logicalName): void
{
    $dir = dirname(__DIR__) . '/database/migrations/';
    $base = substr($logicalName, 0, -4);
    $path = is_file($dir . $base . '.' . $db->driver() . '.sql') ? $dir . $base . '.' . $db->driver() . '.sql' : $dir . $logicalName;
    $sql = (string) file_get_contents($path);

    if (trim($sql) !== '') {
        $db->pdo()->exec($sql);
    }
}

/** true se ha ext-redis e um Redis em TEST_REDIS_HOST (padrao 127.0.0.1:6379) respondendo. */
function redisTestAvailable(): bool
{
    static $available = null;

    if ($available === null) {
        $available = false;

        if (extension_loaded('redis')) {
            try {
                $available = testRedisClient() instanceof Redis;
            } catch (Throwable $exception) {
                $available = false;
            }
        }
    }

    return $available;
}

/**
 * Cliente Redis no banco logico de teste (TEST_REDIS_DB, padrao 15), vazio.
 * Cada chamada abre uma conexao nova (dois processos nos testes de concorrencia).
 */
function testRedisClient(bool $flush = true): Redis
{
    $redis = new Redis();
    $redis->connect(getenv('TEST_REDIS_HOST') ?: '127.0.0.1', (int) (getenv('TEST_REDIS_PORT') ?: 6379), 1.0);

    if ((getenv('TEST_REDIS_PASSWORD') ?: '') !== '') {
        $redis->auth((string) getenv('TEST_REDIS_PASSWORD'));
    }

    $redis->select((int) (getenv('TEST_REDIS_DB') ?: 15));

    if ($flush) {
        $redis->flushDB();
    }

    return $redis;
}

/** RedisConnection de teste com prefixo proprio. */
function testRedisConnection(bool $flush = true): App\Redis\RedisConnection
{
    return new App\Redis\RedisConnection(testRedisClient($flush), 'test:');
}

require_once __DIR__ . '/tests/support/mysql_to_pgsql.php';
require_once __DIR__ . '/tests/config_test.php';
require_once __DIR__ . '/tests/env_usage_test.php';
require_once __DIR__ . '/tests/http_usage_test.php';
require_once __DIR__ . '/tests/container_test.php';
require_once __DIR__ . '/tests/contracts/lock_provider_contract.php';
require_once __DIR__ . '/tests/lock_test.php';
require_once __DIR__ . '/tests/contracts/cache_store_contract.php';
require_once __DIR__ . '/tests/cache_test.php';
require_once __DIR__ . '/tests/contracts/queue_driver_contract.php';
require_once __DIR__ . '/tests/queue_test.php';
require_once __DIR__ . '/tests/queue_worker_test.php';
require_once __DIR__ . '/tests/cron_expression_test.php';
require_once __DIR__ . '/tests/schedule_test.php';
require_once __DIR__ . '/tests/mail_queue_test.php';
require_once __DIR__ . '/tests/search_test.php';
require_once __DIR__ . '/tests/doctor_test.php';
require_once __DIR__ . '/tests/env_writer_test.php';
require_once __DIR__ . '/tests/migrator_test.php';
require_once __DIR__ . '/tests/install_state_test.php';
require_once __DIR__ . '/tests/user_password_test.php';
require_once __DIR__ . '/tests/requirements_test.php';
require_once __DIR__ . '/tests/install_database_test.php';
require_once __DIR__ . '/tests/router_middleware_test.php';
require_once __DIR__ . '/tests/router_rest_test.php';
require_once __DIR__ . '/tests/api_test.php';
require_once __DIR__ . '/tests/model_test.php';
require_once __DIR__ . '/tests/asset_test.php';
require_once __DIR__ . '/tests/icon_test.php';
require_once __DIR__ . '/tests/menu_test.php';
require_once __DIR__ . '/tests/database_test.php';
require_once __DIR__ . '/tests/dialect_test.php';
require_once __DIR__ . '/tests/mysql_to_pgsql_test.php';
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
require_once __DIR__ . '/tests/http_client_test.php';
require_once __DIR__ . '/tests/http_facade_test.php';
require_once __DIR__ . '/tests/contracts/disk_contract.php';
require_once __DIR__ . '/tests/storage_manager_test.php';
require_once __DIR__ . '/tests/s3_test.php';
require_once __DIR__ . '/tests/google_drive_test.php';
require_once __DIR__ . '/tests/storage_transfer_test.php';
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
require_once __DIR__ . '/tests/grid_test.php';
require_once __DIR__ . '/tests/user_service_test.php';
require_once __DIR__ . '/tests/user_requests_test.php';
require_once __DIR__ . '/tests/api_users_test.php';
require_once __DIR__ . '/tests/jwt_keys_test.php';
require_once __DIR__ . '/tests/jwt_attacks_test.php';
require_once __DIR__ . '/tests/jwt_repositories_test.php';
require_once __DIR__ . '/tests/api_token_service_test.php';
require_once __DIR__ . '/tests/api_auth_test.php';
require_once __DIR__ . '/tests/jwt_key_generator_test.php';
require_once __DIR__ . '/tests/redis_test.php';

foreach ($GLOBALS['test_temp_dirs'] as $dir) {
    removeDir($dir);
}

echo "\n{$GLOBALS['test_count']} testes, {$GLOBALS['test_failures']} falhas\n";

exit($GLOBALS['test_failures'] > 0 ? 1 : 0);
