<?php

namespace App\Database\Dialect;

use InvalidArgumentException;

/** Checagem de nomes de tabela/coluna, a mesma regra do Validator. */
final class Identifiers
{
    public static function check(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException("Identificador invalido: {$name}");
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $uniqueBy
     * @param list<string> $updateColumns
     * @return array{0: list<string>, 1: string, 2: array<string, mixed>}
     */
    public static function upsertParts(string $table, array $values, array $uniqueBy, array $updateColumns): array
    {
        self::check($table);
        $columns = array_map(fn ($column) => self::check((string) $column), array_keys($values));
        array_map(self::check(...), $uniqueBy);
        array_map(self::check(...), $updateColumns);

        $insert = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_map(fn ($column) => ':' . $column, $columns)) . ')';

        return [$columns, $insert, $values];
    }
}
