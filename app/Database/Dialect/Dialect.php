<?php

namespace App\Database\Dialect;

/**
 * Diferencas de SQL entre os bancos suportados. Quem monta SQL que precisa
 * rodar em MySQL e PostgreSQL pergunta aqui em vez de escrever a variante.
 */
interface Dialect
{
    /**
     * INSERT que atualiza a linha quando a chave unica ja existe.
     * $values e coluna => valor; os params voltam com as chaves iguais as colunas.
     *
     * @param array<string, mixed> $values
     * @param list<string> $uniqueBy
     * @param list<string> $updateColumns
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function upsert(string $table, array $values, array $uniqueBy, array $updateColumns): array;

    /** Expressao SQL do instante atual em UTC. */
    public function utcNow(): string;

    /** Operador de busca sem diferenciar maiusculas: LIKE (MySQL) ou ILIKE. */
    public function like(): string;

    public function quoteIdentifier(string $name): string;

    /** Comparacao sem diferenciar maiusculas; $placeholder vem sem os dois-pontos. */
    public function lowerEquals(string $column, string $placeholder): string;

    /** SQL que devolve uma coluna com os nomes das tabelas. */
    public function listTables(): string;

    public function dropTable(string $table): string;
}
