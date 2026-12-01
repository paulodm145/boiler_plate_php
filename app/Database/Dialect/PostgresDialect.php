<?php

namespace App\Database\Dialect;

final class PostgresDialect implements Dialect
{
    public function upsert(string $table, array $values, array $uniqueBy, array $updateColumns): array
    {
        [, $insert, $params] = Identifiers::upsertParts($table, $values, $uniqueBy, $updateColumns);
        $updates = array_map(fn ($column) => $column . ' = EXCLUDED.' . $column, $updateColumns);

        return [
            'sql' => $insert . ' ON CONFLICT (' . implode(', ', $uniqueBy) . ') DO UPDATE SET ' . implode(', ', $updates),
            'params' => $params,
        ];
    }

    public function utcNow(): string
    {
        return "(now() AT TIME ZONE 'utc')";
    }

    public function like(): string
    {
        return 'ILIKE';
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function lowerEquals(string $column, string $placeholder): string
    {
        return 'LOWER(' . $column . '::text) = LOWER(:' . $placeholder . ')';
    }

    public function listTables(): string
    {
        return 'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()';
    }

    public function dropTable(string $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->quoteIdentifier(Identifiers::check($table)) . ' CASCADE';
    }
}
