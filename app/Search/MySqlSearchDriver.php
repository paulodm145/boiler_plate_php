<?php

namespace App\Search;

use App\Database\Database;
use RuntimeException;

/**
 * Indice FULLTEXT de nome <tabela>_search_index, em BOOLEAN MODE: cada termo
 * vira +termo* (obrigatorio, prefixo). Termos menores que
 * innodb_ft_min_token_size (3) nao estao no indice e sao descartados. A
 * collation utf8mb4_unicode_ci ja ignora acento e maiuscula.
 */
final class MySqlSearchDriver implements SearchDriver
{
    private const MIN_TOKEN = 3;

    /** @var array<string, string> tabela => lista de colunas do indice, por processo */
    private static array $columns = [];

    public function build(Database $database, string $table, array $terms): ?array
    {
        $terms = array_values(array_filter($terms, static fn (string $term): bool => mb_strlen($term) >= self::MIN_TOKEN));

        if ($terms === []) {
            return null;
        }

        $match = 'MATCH(' . $this->columns($database, $table) . ')';
        $query = implode(' ', array_map(static fn (string $term): string => '+' . $term . '*', $terms));

        return [
            'where' => $match . ' AGAINST(:search_query IN BOOLEAN MODE)',
            'order' => $match . ' AGAINST(:search_query2 IN BOOLEAN MODE) DESC',
            'params' => ['search_query' => $query, 'search_query2' => $query],
        ];
    }

    private function columns(Database $database, string $table): string
    {
        $index = $table . '_search_index';
        $key = $index . '@' . spl_object_id($database->pdo());

        if (!isset(self::$columns[$key])) {
            $rows = $database->fetchAll(
                "SELECT COLUMN_NAME AS column_name FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index AND INDEX_TYPE = 'FULLTEXT'
                 ORDER BY SEQ_IN_INDEX",
                ['table' => $table, 'index' => $index]
            );

            if ($rows === []) {
                throw new RuntimeException(
                    'Tabela ' . $table . ' nao tem o indice FULLTEXT ' . $index . ' (veja docs/busca.md).'
                );
            }

            self::$columns[$key] = implode(', ', array_map(
                static fn (array $row): string => $table . '.' . $row['column_name'],
                $rows
            ));
        }

        return self::$columns[$key];
    }
}
