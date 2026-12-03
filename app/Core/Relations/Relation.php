<?php

namespace App\Core\Relations;

use App\Core\Model;
use App\Core\QueryBuilder;

/**
 * Relacao entre models. Sob demanda ($autor->livros), filtra pela chave do
 * model pai; carregada antes (QueryBuilder::with()), busca a relacao de toda
 * a lista numa consulta so, com WHERE ... IN, e distribui os resultados.
 * Filtros escritos no metodo da relacao (->where(), ->orderBy()) valem nos
 * dois casos.
 */
abstract class Relation
{
    protected QueryBuilder $query;
    protected Model $parent;
    protected string $relatedClass;
    private bool $constrained = false;

    public function __construct(string $relatedClass, Model $parent)
    {
        $this->relatedClass = $relatedClass;
        $this->parent = $parent;
        // Pai buscado numa conexao escolhida na hora (Model::on): a relacao vai junto.
        $this->query = $relatedClass::on($parent->getDatabase());
    }

    abstract public function getResults();

    /**
     * Carrega a relacao de todos os $parents numa consulta e grava em cada um
     * com setRelation($name, ...). Devolve os models relacionados (para o
     * proximo nivel de with('a.b')).
     *
     * @param list<Model> $parents
     * @return list<Model>
     */
    abstract public function eagerLoad(array $parents, string $name): array;

    /** Filtro pela chave do pai, para o carregamento sob demanda. */
    abstract protected function addConstraints(): void;

    public function where(string $column, $operatorOrValue, $value = null): self
    {
        if (func_num_args() === 2) {
            $this->query->where($column, $operatorOrValue);
        } else {
            $this->query->where($column, $operatorOrValue, $value);
        }

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->query->orderBy($column, $direction);

        return $this;
    }

    public function get(): array
    {
        return $this->constrainedQuery()->get();
    }

    public function first(): ?Model
    {
        return $this->constrainedQuery()->first();
    }

    protected function constrainedQuery(): QueryBuilder
    {
        if (!$this->constrained) {
            $this->addConstraints();
            $this->constrained = true;
        }

        return $this->query;
    }

    /** Valores distintos e nao nulos de $column nos models. */
    protected static function keys(array $models, string $column): array
    {
        $keys = [];

        foreach ($models as $model) {
            $value = $model->getAttribute($column);

            if ($value !== null) {
                $keys[(string) $value] = $value;
            }
        }

        return array_values($keys);
    }

    /** @return array<string, list<Model>> models agrupados pelo valor de $column */
    protected static function groupBy(array $models, string $column): array
    {
        $groups = [];

        foreach ($models as $model) {
            $groups[(string) $model->getAttribute($column)][] = $model;
        }

        return $groups;
    }
}
