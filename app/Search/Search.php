<?php

namespace App\Search;

use App\Database\Database;
use App\Database\Dialect\Identifiers;

/**
 * Busca textual por tabela, com o melhor de cada banco (docs/busca.md):
 *
 *     $search = Search::for('posts', $list->search());
 *     if ($search !== null) {
 *         $sql .= ' WHERE ' . $search['where'];
 *         $params += $search['params'];
 *         $order = $search['order'];
 *     }
 *
 * O termo do usuario nunca vira sintaxe de busca: so letras e numeros passam,
 * e o texto vai sempre por placeholder.
 */
final class Search
{
    private const MAX_TERMS = 10;

    private function __construct()
    {
    }

    /** @return array{where: string, order: string, params: array<string, string>}|null null se o termo ficou vazio */
    public static function for(string $table, string $term, ?Database $database = null): ?array
    {
        $table = Identifiers::check($table);
        $database ??= Database::shared();
        $driver = $database->driver() === 'pgsql' ? new PostgresSearchDriver() : new MySqlSearchDriver();

        return $driver->build($database, $table, self::terms($term));
    }

    /**
     * Palavras do termo: so letras e numeros (qualquer outro caractere separa),
     * minusculas, sem repetir, no maximo 10.
     *
     * @return list<string>
     */
    public static function terms(string $term): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY);

        return array_slice(array_values(array_unique($words === false ? [] : $words)), 0, self::MAX_TERMS);
    }
}
