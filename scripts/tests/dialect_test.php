<?php

declare(strict_types=1);

use App\Database\Dialect\MySqlDialect;
use App\Database\Dialect\PostgresDialect;

echo "\nDialect\n";

it('upsert gera ON DUPLICATE KEY no MySQL e ON CONFLICT no Postgres', function (): void {
    $values = ['setting_key' => 'k', 'setting_value' => 'v'];
    $mysql = (new MySqlDialect())->upsert('settings', $values, ['setting_key'], ['setting_value']);
    $pgsql = (new PostgresDialect())->upsert('settings', $values, ['setting_key'], ['setting_value']);

    assertSame(
        'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
        $mysql['sql']
    );
    assertSame(
        'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value) ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value',
        $pgsql['sql']
    );
    assertSame($values, $mysql['params']);
    assertSame($values, $pgsql['params']);
});

it('upsert recusa nomes fora de ^[a-z_][a-z0-9_]*$', function (): void {
    foreach ([new MySqlDialect(), new PostgresDialect()] as $dialect) {
        assertThrows(fn () => $dialect->upsert('settings; DROP', ['a' => 1], ['a'], ['a']));
        assertThrows(fn () => $dialect->upsert('t', ['a b' => 1], ['a'], ['a']));
        assertThrows(fn () => $dialect->upsert('t', ['a' => 1], ['a;'], ['a']));
        assertThrows(fn () => $dialect->upsert('t', ['a' => 1], ['a'], ['A']));
        assertThrows(fn () => $dialect->dropTable('t; x'));
    }
});

it('utcNow, like, quoteIdentifier e lowerEquals diferem por dialeto', function (): void {
    $mysql = new MySqlDialect();
    $pgsql = new PostgresDialect();

    assertSame('UTC_TIMESTAMP()', $mysql->utcNow());
    assertSame("(now() AT TIME ZONE 'utc')", $pgsql->utcNow());
    assertSame('LIKE', $mysql->like());
    assertSame('ILIKE', $pgsql->like());
    assertSame('`a``b`', $mysql->quoteIdentifier('a`b'));
    assertSame('"a""b"', $pgsql->quoteIdentifier('a"b'));
    assertSame('email = :email', $mysql->lowerEquals('email', 'email'));
    assertSame('LOWER(email::text) = LOWER(:email)', $pgsql->lowerEquals('email', 'email'));
});

it('dropTable e listTables diferem por dialeto', function (): void {
    assertSame('DROP TABLE IF EXISTS `t`', (new MySqlDialect())->dropTable('t'));
    assertSame('DROP TABLE IF EXISTS "t" CASCADE', (new PostgresDialect())->dropTable('t'));
    assertSame('SHOW TABLES', (new MySqlDialect())->listTables());
    assertSame(
        'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()',
        (new PostgresDialect())->listTables()
    );
});

it('Database::dialect() escolhe o dialeto pelo driver', function (): void {
    $database = testDatabase();
    $expected = $database->driver() === 'pgsql' ? PostgresDialect::class : MySqlDialect::class;

    assertTrue($database->dialect() instanceof $expected);
    assertTrue((new \App\Database\Database($database->pdo(), 'pgsql'))->dialect() instanceof PostgresDialect);
    assertThrows(fn () => (new \App\Database\Database($database->pdo(), 'sqlite'))->dialect());
});
