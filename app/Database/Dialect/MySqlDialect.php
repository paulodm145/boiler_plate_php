<?php

namespace App\Database\Dialect;

final class MySqlDialect implements Dialect
{
    public function upsert(string $table, array $values, array $uniqueBy, array $updateColumns): array
    {
        [, $insert, $params] = Identifiers::upsertParts($table, $values, $uniqueBy, $updateColumns);
        $updates = array_map(fn ($column) => $column . ' = VALUES(' . $column . ')', $updateColumns);

        return ['sql' => $insert . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates), 'params' => $params];
    }

    public function utcNow(): string
    {
        return 'UTC_TIMESTAMP()';
    }

    public function like(): string
    {
        return 'LIKE';
    }

    public function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function lowerEquals(string $column, string $placeholder): string
    {
        // A collation padrao do MySQL ja ignora maiusculas.
        return $column . ' = :' . $placeholder;
    }

    public function listTables(): string
    {
        return 'SHOW TABLES';
    }

    public function dropTable(string $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->quoteIdentifier(Identifiers::check($table));
    }
}
