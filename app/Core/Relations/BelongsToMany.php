<?php

namespace App\Core\Relations;

use App\Core\Model;
use App\Database\Database;

class BelongsToMany extends Relation
{
    private $pivotTable;
    private $foreignPivotKey;
    private $relatedPivotKey;

    public function __construct(string $relatedClass, Model $parent, string $pivotTable, string $foreignPivotKey, string $relatedPivotKey)
    {
        parent::__construct($relatedClass, $parent);

        $this->pivotTable = $pivotTable;
        $this->foreignPivotKey = $foreignPivotKey;
        $this->relatedPivotKey = $relatedPivotKey;
    }

    public function getResults()
    {
        return $this->get();
    }

    public function get(): array
    {
        $ids = $this->relatedIds();

        if (empty($ids)) {
            return [];
        }

        return $this->query->whereIn($this->relatedKey(), $ids)->get();
    }

    public function first(): ?Model
    {
        return $this->get()[0] ?? null;
    }

    public function eagerLoad(array $parents, string $name): array
    {
        $parentKey = $this->parent->getKeyName();
        $parentIds = self::keys($parents, $parentKey);
        $pivot = $parentIds === [] ? [] : $this->pivotRows($parentIds);

        $relatedIds = array_values(array_unique(array_column($pivot, $this->relatedPivotKey)));
        $related = $relatedIds === [] ? [] : $this->query->whereIn($this->relatedKey(), $relatedIds)->get();
        $byId = self::groupBy($related, $this->relatedKey());

        $byParent = [];

        foreach ($pivot as $row) {
            foreach ($byId[(string) $row[$this->relatedPivotKey]] ?? [] as $model) {
                $byParent[(string) $row[$this->foreignPivotKey]][] = $model;
            }
        }

        foreach ($parents as $parent) {
            $parent->setRelation($name, $byParent[(string) $parent->getAttribute($parentKey)] ?? []);
        }

        return $related;
    }

    /** Nao usado: get() filtra pela tabela pivot. */
    protected function addConstraints(): void
    {
    }

    private function relatedKey(): string
    {
        $relatedClass = $this->relatedClass;

        return (new $relatedClass())->getKeyName();
    }

    /** Linhas da pivot de todos os pais, numa consulta. */
    private function pivotRows(array $parentIds): array
    {
        $placeholders = [];
        $params = [];

        foreach (array_values($parentIds) as $index => $id) {
            $placeholders[] = ':parent_' . $index;
            $params['parent_' . $index] = $id;
        }

        return $this->connection()->fetchAll(
            'SELECT ' . $this->foreignPivotKey . ', ' . $this->relatedPivotKey . ' FROM ' . $this->pivotTable
                . ' WHERE ' . $this->foreignPivotKey . ' IN (' . implode(', ', $placeholders) . ')',
            $params
        );
    }

    // Check-then-insert, nao atomico: sob escrita concorrente na mesma
    // dupla (foreignPivotKey, relatedPivotKey), duas chamadas podem ambas
    // ver "nao existe" e inserir duas linhas. Deliberado — esta camada nao
    // assume UNIQUE KEY na tabela pivot; um projeto que precise de garantia
    // sob concorrencia deve adicionar essa constraint no proprio schema.
    public function attach(int $relatedId): void
    {
        $parentId = $this->parentId();

        $existing = $this->connection()->fetch(
            'SELECT ' . $this->foreignPivotKey . ' FROM ' . $this->pivotTable
                . ' WHERE ' . $this->foreignPivotKey . ' = :parent_id AND ' . $this->relatedPivotKey . ' = :related_id',
            ['parent_id' => $parentId, 'related_id' => $relatedId]
        );

        if ($existing !== null) {
            return;
        }

        $this->connection()->execute(
            'INSERT INTO ' . $this->pivotTable . ' (' . $this->foreignPivotKey . ', ' . $this->relatedPivotKey . ')'
                . ' VALUES (:parent_id, :related_id)',
            ['parent_id' => $parentId, 'related_id' => $relatedId]
        );
    }

    public function detach(int $relatedId): void
    {
        $parentId = $this->parentId();

        $this->connection()->execute(
            'DELETE FROM ' . $this->pivotTable
                . ' WHERE ' . $this->foreignPivotKey . ' = :parent_id AND ' . $this->relatedPivotKey . ' = :related_id',
            ['parent_id' => $parentId, 'related_id' => $relatedId]
        );
    }

    public function sync(array $relatedIds): void
    {
        foreach ($this->relatedIds() as $currentId) {
            if (!in_array($currentId, $relatedIds, true)) {
                $this->detach($currentId);
            }
        }

        foreach ($relatedIds as $relatedId) {
            $this->attach($relatedId);
        }
    }

    private function relatedIds(): array
    {
        $rows = $this->connection()->fetchAll(
            'SELECT ' . $this->relatedPivotKey . ' FROM ' . $this->pivotTable . ' WHERE ' . $this->foreignPivotKey . ' = :parent_id',
            ['parent_id' => $this->parentId()]
        );

        $column = $this->relatedPivotKey;

        return array_map(function (array $row) use ($column): int {
            return (int) $row[$column];
        }, $rows);
    }

    private function parentId(): int
    {
        return (int) $this->parent->getAttribute($this->parent->getKeyName());
    }

    private function connection(): Database
    {
        $parentClass = get_class($this->parent);

        return $this->parent->getDatabase() ?? $parentClass::connection();
    }
}
