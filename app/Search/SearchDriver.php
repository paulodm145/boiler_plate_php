<?php

namespace App\Search;

use App\Database\Database;

/** SQL de busca textual de cada banco, a partir de termos ja limpos por Search::terms(). */
interface SearchDriver
{
    /**
     * @param list<string> $terms palavras sem operador, minusculas
     * @return array{where: string, order: string, params: array<string, string>}|null null se nenhum termo serve
     */
    public function build(Database $database, string $table, array $terms): ?array;
}
