<?php

declare(strict_types=1);

use App\Cache\Cache;
use App\Cache\CacheManager;
use App\Cache\MySqlCacheStore;
use App\Cache\PostgresCacheStore;
use App\Core\Config;
use App\Database\Database;

echo "\nCache\n";

/** Banco de teste vazio com a tabela cache da migration real. */
function cacheTestDatabase(): Database
{
    $db = testDatabase();
    runMigrationFixture($db, '006_create_cache_table.sql');

    return $db;
}

$makeCacheStore = static function () {
    $db = cacheTestDatabase();

    return $db->driver() === 'pgsql' ? new PostgresCacheStore($db) : new MySqlCacheStore($db);
};

$expireCacheKey = static function ($store, string $key): void {
    $store->database()->execute(
        'UPDATE cache SET expires_at = :past WHERE cache_key = :key',
        ['past' => gmdate('Y-m-d H:i:s', time() - 10), 'key' => $key]
    );
};

cacheStoreContract('Cache (' . (getenv('TEST_DB_CONNECTION') ?: 'mysql') . ')', $makeCacheStore, $expireCacheKey);

it('no Postgres a tabela cache e UNLOGGED', function (): void {
    $db = cacheTestDatabase();

    if ($db->driver() !== 'pgsql') {
        return;
    }

    $row = $db->fetch("SELECT relpersistence FROM pg_class WHERE relname = 'cache'");
    assertSame('u', $row['relpersistence']);
});

it('Cache guarda e devolve array aninhado, int, bool e null com os tipos certos', function () use ($makeCacheStore): void {
    Cache::swap($makeCacheStore());

    try {
        Cache::put('arr', ['a' => ['b' => [1, 2]], 'c' => 'ç'], 60);
        Cache::put('int', 42, 60);
        Cache::put('bool', false, 60);
        Cache::put('null', null, 60);

        assertSame(['a' => ['b' => [1, 2]], 'c' => 'ç'], Cache::get('arr'));
        assertSame(42, Cache::get('int'));
        assertSame(false, Cache::get('bool'));
        assertSame(null, Cache::get('null', 'padrao'), 'null gravado nao e chave ausente');
        assertSame('padrao', Cache::get('ausente', 'padrao'));
    } finally {
        Cache::reset();
    }
});

it('Cache::put com objeto lanca InvalidArgumentException e nao grava', function () use ($makeCacheStore): void {
    Cache::swap($makeCacheStore());

    try {
        assertThrows(fn () => Cache::put('obj', new stdClass(), 60));
        assertThrows(fn () => Cache::put('obj', ['dentro' => [new stdClass()]], 60));
        assertSame('nada', Cache::get('obj', 'nada'));
    } finally {
        Cache::reset();
    }
});

it('Cache::put com ttl zero ou negativo apaga a chave', function () use ($makeCacheStore): void {
    Cache::swap($makeCacheStore());

    try {
        Cache::put('a', 1, 60);
        Cache::put('a', 2, 0);
        assertSame('nada', Cache::get('a', 'nada'));
    } finally {
        Cache::reset();
    }
});

it('Cache::remember chama o callback uma vez so', function () use ($makeCacheStore): void {
    Cache::swap($makeCacheStore());
    $calls = 0;
    $fn = function () use (&$calls): array {
        $calls++;

        return ['ok' => true];
    };

    try {
        assertSame(['ok' => true], Cache::remember('r', 60, $fn));
        assertSame(['ok' => true], Cache::remember('r', 60, $fn));
        assertSame(1, $calls);
    } finally {
        Cache::reset();
    }
});

it('Cache::add, increment, pull e forget pela fachada', function () use ($makeCacheStore): void {
    Cache::swap($makeCacheStore());

    try {
        assertTrue(Cache::add('a', 'x', 60));
        assertFalse(Cache::add('a', 'y', 60));
        assertSame(1, Cache::increment('n'));
        assertSame(11, Cache::increment('n', 10));
        assertSame('x', Cache::pull('a'));
        assertSame('nada', Cache::get('a', 'nada'));
        assertFalse(Cache::forget('a'));
    } finally {
        Cache::reset();
    }
});

it('CACHE_PREFIX vai na chave gravada', function () use ($makeCacheStore): void {
    $store = $makeCacheStore();
    Cache::swap($store);

    try {
        Config::set('cache.prefix', 'app1:');
        Cache::put('chave', 1, 60);
        assertSame('1', $store->get('app1:chave'));
        assertSame(null, $store->get('chave'));
        assertSame(1, Cache::get('chave'));
    } finally {
        Config::reset('cache');
        Cache::reset();
    }
});

it('CacheManager escolhe o store pelo driver do banco e recusa driver desconhecido', function (): void {
    $db = testConnection();
    $expected = $db->driver() === 'pgsql' ? PostgresCacheStore::class : MySqlCacheStore::class;
    assertSame($expected, get_class((new CacheManager($db))->store()));

    try {
        Config::set('cache.driver', 'memcached');
        try {
            (new CacheManager($db))->store();
            throw new RuntimeException('deveria ter lancado');
        } catch (InvalidArgumentException $exception) {
            assertContains('memcached', $exception->getMessage());
        }
    } finally {
        Config::reset('cache');
    }
});

it('migration 006 roda numa instalacao existente sem mexer nas anteriores', function (): void {
    $db = testDatabase();
    $migrator = new App\Core\Migrator($db, dirname(__DIR__, 2) . '/database/migrations');
    $migrator->run();

    $tables = array_map('strval', $db->pdo()->query($db->dialect()->listTables())->fetchAll(PDO::FETCH_COLUMN));
    assertTrue(in_array('cache', $tables, true));
    assertSame([], $migrator->pending());
});
