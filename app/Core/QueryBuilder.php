<?php

namespace App\Core;

use App\Database\Database;
use App\Database\Page;
use App\Http\ListQuery;
use InvalidArgumentException;
use LogicException;

/**
 * Consultas simples sobre a tabela de um Model: filtros, ordem, paginacao e
 * UPDATE/DELETE em lote. Consulta complexa (joins, agregacoes, subconsultas,
 * upsert, SQL de um banco so) e SQL puro no repositorio.
 *
 *     User::query($this->database)->select('uuid', 'name')->where('uuid', $uuid)->first()?->toArray();
 *     RefreshToken::query($db)->where('family_id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
 */
class QueryBuilder
{
    private static $operators = ['=', '!=', '>', '>=', '<', '<=', 'LIKE'];

    private $modelClass;
    private $table;
    private ?Database $database;
    private array $columns = ['*'];
    private $wheres = [];
    private $bindings = [];
    private $paramCounter = 0;
    private array $orders = [];
    private $limitValue;
    private $offsetValue;
    private ?string $orderByRaw = null;
    private bool $lockForUpdate = false;
    private array $eager = [];

    /** with('a.b') vai ate dois niveis: mais que isso e consulta para SQL puro. */
    public const MAX_EAGER_DEPTH = 2;

    /** $database: conexao explicita (a do repositorio); null = a do Model. */
    public function __construct(string $modelClass, ?Database $database = null)
    {
        $this->modelClass = $modelClass;
        $this->table = (new $modelClass())->getTable();
        $this->database = $database;
    }

    // $column (aqui e em select()/orderBy()/whereIn()/update()) e concatenado
    // direto na SQL, sem allowlist — so o $operator passa por validacao. Isso
    // espelha o resto do boilerplate: nomes de coluna sao sempre literais
    // escritos no codigo (nunca vindos de input do usuario), o mesmo modelo de
    // confianca que Database::fetch()/execute() ja usam em toda a camada de
    // Repository. Nunca construa um $column a partir de input externo.
    public function select(string ...$columns): self
    {
        $this->columns = $columns === [] ? ['*'] : $columns;

        return $this;
    }

    public function where(string $column, $operatorOrValue, $value = null): self
    {
        if (func_num_args() === 2) {
            $operator = '=';
            $boundValue = $operatorOrValue;
        } else {
            $operator = $operatorOrValue;
            $boundValue = $value;
        }

        if (!in_array($operator, self::$operators, true)) {
            throw new InvalidArgumentException('Operador nao suportado: ' . $operator);
        }

        $param = $this->nextParam();

        if ($operator === 'LIKE') {
            $operator = $this->connection()->dialect()->like();
        }

        $this->wheres[] = $column . ' ' . $operator . ' :' . $param;
        $this->bindings[$param] = $boundValue;

        return $this;
    }

    public function whereNull(string $column): self
    {
        $this->wheres[] = $column . ' IS NULL';

        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $this->wheres[] = $column . ' IS NOT NULL';

        return $this;
    }

    /**
     * Trecho de WHERE escrito a mao, para o que where() nao cobre (OR, funcoes
     * do dialect). Use placeholders com nome proprio (nao "p0", "p1"...) e um
     * por ocorrencia: com prepares nativos o mesmo nome nao pode repetir.
     *
     *     ->whereRaw($dialect->lowerEquals('email', 'email'), ['email' => $email])
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $this->wheres[] = '(' . $sql . ')';
        $this->bindings = array_merge($this->bindings, $bindings);

        return $this;
    }

    /**
     * (a LIKE :x OR b LIKE :y ...) com o mesmo valor, um placeholder por coluna e
     * o LIKE do dialect (ILIKE no PostgreSQL). Busca de listagem:
     *
     *     ->whereLikeAny(['name', 'email'], '%' . $term . '%')
     */
    public function whereLikeAny(array $columns, string $value): self
    {
        if ($columns === []) {
            return $this;
        }

        $prefix = $this->nextParam();
        $like = $this->connection()->dialect()->like();
        $parts = [];

        foreach (array_values($columns) as $index => $column) {
            $name = $prefix . '_' . $index;
            $parts[] = $column . ' ' . $like . ' :' . $name;
            $this->bindings[$name] = $value;
        }

        $this->wheres[] = '(' . implode(' OR ', $parts) . ')';

        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        if (empty($values)) {
            $this->wheres[] = '1 = 0';

            return $this;
        }

        $prefix = $this->nextParam();
        $placeholders = [];

        foreach (array_values($values) as $index => $value) {
            $name = $prefix . '_' . $index;
            $placeholders[] = ':' . $name;
            $this->bindings[$name] = $value;
        }

        $this->wheres[] = $column . ' IN (' . implode(', ', $placeholders) . ')';

        return $this;
    }

    /** Cada chamada acrescenta uma coluna: ->orderBy('failed_at', 'desc')->orderBy('id', 'desc'). */
    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->orders[] = $column . ' ' . (strtolower($direction) === 'desc' ? 'desc' : 'asc');

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limitValue = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offsetValue = $offset;

        return $this;
    }

    /**
     * Carrega relacoes de todos os resultados de uma vez (evita N+1): uma
     * consulta por relacao, com WHERE ... IN, em vez de uma por linha.
     *
     *     Book::query()->with('author', 'tags')->get();     // 3 consultas, qualquer que seja o total
     *     Book::query()->with('author.country')->get();     // dois niveis, o maximo
     *
     * Para o simples (um ou dois relacionamentos). Relatorio, agregacao ou
     * relacao com regra e SQL puro no repositorio.
     */
    public function with(string ...$relations): self
    {
        foreach ($relations as $relation) {
            $path = explode('.', $relation);

            if (count($path) > self::MAX_EAGER_DEPTH) {
                throw new InvalidArgumentException(
                    "with('{$relation}'): no maximo " . self::MAX_EAGER_DEPTH . ' niveis; para mais, escreva a consulta em SQL puro.'
                );
            }

            $level = &$this->eager;

            foreach ($path as $name) {
                $level[$name] ??= [];
                $level = &$level[$name];
            }

            unset($level);
        }

        return $this;
    }

    /** SELECT ... FOR UPDATE: trava as linhas ate o fim da transacao (so vale dentro de uma). */
    public function lockForUpdate(): self
    {
        $this->lockForUpdate = true;

        return $this;
    }

    public function get(): array
    {
        $rows = $this->connection()->fetchAll($this->toSql(), $this->bindings);
        $modelClass = $this->modelClass;
        $models = [];

        foreach ($rows as $row) {
            $models[] = $modelClass::hydrate($row, $this->database);
        }

        if (count($models) > 1) {
            foreach ($models as $model) {
                $model->markInCollection();
            }
        }

        if ($models !== [] && $this->eager !== []) {
            self::eagerLoad($models, $this->eager);
        }

        return $models;
    }

    public function first(): ?Model
    {
        $originalLimit = $this->limitValue;
        $this->limitValue = 1;
        $results = $this->get();
        $this->limitValue = $originalLimit;

        return count($results) > 0 ? $results[0] : null;
    }

    /** Como get(), mas cada linha ja como array (o formato que os repositorios devolvem). */
    public function toArray(): array
    {
        return array_map(static fn (Model $model): array => $model->toArray(), $this->get());
    }

    public function count(): int
    {
        $sql = 'SELECT COUNT(*) AS aggregate FROM ' . $this->table . $this->whereSql();
        $row = $this->connection()->fetch($sql, $this->bindings);

        return $row === null ? 0 : (int) $row['aggregate'];
    }

    public function exists(): bool
    {
        return $this->connection()->fetch(
            'SELECT 1 AS found FROM ' . $this->table . $this->whereSql() . ' LIMIT 1',
            $this->bindings
        ) !== null;
    }

    /** Cria e grava um model nesta conexao. */
    public function create(array $attributes): Model
    {
        $modelClass = $this->modelClass;
        $model = new $modelClass($attributes);
        $model->useDatabase($this->database);

        return $model->save();
    }

    /** UPDATE em lote nas linhas do filtro; devolve quantas mudaram. */
    public function update(array $values): int
    {
        return $this->runUpdate($values);
    }

    /** column = column + $amount (atomico no banco), mais $extra; devolve quantas mudaram. */
    public function increment(string $column, int $amount = 1, array $extra = []): int
    {
        return $this->runUpdate($extra, [$column . ' = ' . $column . ' + ' . $amount]);
    }

    /** DELETE em lote nas linhas do filtro; devolve quantas sairam. */
    public function delete(): int
    {
        $this->assertFiltered('delete');

        return $this->connection()
            ->query('DELETE FROM ' . $this->table . $this->whereSql(), $this->bindings)
            ->rowCount();
    }

    /**
     * Pagina com os parametros da ListQuery. A ordenacao vem do mapa de colunas
     * permitidas da ListQuery (o orderBy() do builder e ignorado aqui); pagina alem da
     * ultima vira a ultima. $tieBreaker desempata a ordem (ex.: 'id ASC'), para
     * nenhuma linha pular ou repetir entre paginas.
     */
    public function paginate(ListQuery $list, string $tieBreaker = ''): Page
    {
        $total = $this->count();
        $page = min($list->page(), Page::pagesFor($total, $list->perPage()));

        $this->orderByRaw = $list->orderBy($tieBreaker) ?: null;
        $this->limitValue = $list->perPage();
        $this->offsetValue = ($page - 1) * $list->perPage();

        return new Page($total === 0 ? [] : $this->get(), $total, $page, $list->perPage());
    }

    /**
     * @param list<Model> $models
     * @param array<string, array> $tree relacao => sub-relacoes
     */
    private static function eagerLoad(array $models, array $tree): void
    {
        foreach ($tree as $name => $nested) {
            $relation = method_exists($models[0], $name) ? $models[0]->$name() : null;

            if (!$relation instanceof Relations\Relation) {
                throw new InvalidArgumentException("with('{$name}'): " . get_class($models[0]) . " nao tem a relacao {$name}().");
            }

            $related = $relation->eagerLoad($models, $name);

            if ($nested !== [] && $related !== []) {
                self::eagerLoad($related, $nested);
            }
        }
    }

    private function runUpdate(array $values, array $rawAssignments = []): int
    {
        $this->assertFiltered('update');

        $assignments = $rawAssignments;
        $params = [];

        foreach ($values as $column => $value) {
            $param = 'u_' . $column;
            $assignments[] = $column . ' = :' . $param;
            $params[$param] = $value;
        }

        if ($assignments === []) {
            return 0;
        }

        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', $assignments) . $this->whereSql();

        return $this->connection()->query($sql, array_merge($params, $this->bindings))->rowCount();
    }

    /** UPDATE/DELETE sem filtro mexeria na tabela inteira: so de proposito, em SQL puro. */
    private function assertFiltered(string $operation): void
    {
        if ($this->wheres === []) {
            throw new LogicException($operation . '() sem where() em ' . $this->table . ': use SQL puro se for mesmo a tabela toda.');
        }
    }

    private function nextParam(): string
    {
        return 'p' . $this->paramCounter++;
    }

    private function whereSql(): string
    {
        return $this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : '';
    }

    private function toSql(): string
    {
        $sql = 'SELECT ' . implode(', ', $this->columns) . ' FROM ' . $this->table . $this->whereSql();

        if ($this->orderByRaw !== null) {
            $sql .= ' ORDER BY ' . $this->orderByRaw;
        } elseif ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }

        if ($this->limitValue !== null) {
            $sql .= ' LIMIT ' . (int) $this->limitValue;
        }

        if ($this->offsetValue !== null) {
            $sql .= ' OFFSET ' . (int) $this->offsetValue;
        }

        if ($this->lockForUpdate) {
            $sql .= ' FOR UPDATE';
        }

        return $sql;
    }

    private function connection(): Database
    {
        if ($this->database !== null) {
            return $this->database;
        }

        $modelClass = $this->modelClass;

        return $modelClass::connection();
    }
}
