<?php

namespace App\Search;

use App\Database\Database;

/**
 * Coluna search_vector (tsvector gerado com config portuguese e f_unaccent) +
 * indice GIN. Cada termo vira prefixo (termo:*) e os termos sao ligados com &.
 */
final class PostgresSearchDriver implements SearchDriver
{
    public function build(Database $database, string $table, array $terms): ?array
    {
        if ($terms === []) {
            return null;
        }

        $query = implode(' & ', array_map(static fn (string $term): string => $term . ':*', $terms));
        $tsquery = "to_tsquery('portuguese', f_unaccent(:%s))";

        return [
            'where' => $table . '.search_vector @@ ' . sprintf($tsquery, 'search_query'),
            'order' => 'ts_rank(' . $table . '.search_vector, ' . sprintf($tsquery, 'search_query2') . ') DESC',
            'params' => ['search_query' => $query, 'search_query2' => $query],
        ];
    }
}
