<?php

namespace App\Core\Relations;

use App\Core\Model;

class BelongsTo extends Relation
{
    public function __construct(
        string $relatedClass,
        Model $parent,
        private string $foreignKey,
        private string $ownerKey
    ) {
        parent::__construct($relatedClass, $parent);
    }

    public function getResults()
    {
        return $this->first();
    }

    public function eagerLoad(array $parents, string $name): array
    {
        $keys = self::keys($parents, $this->foreignKey);
        $related = $keys === [] ? [] : $this->query->whereIn($this->ownerKey, $keys)->get();
        $owners = self::groupBy($related, $this->ownerKey);

        foreach ($parents as $parent) {
            $parent->setRelation($name, $owners[(string) $parent->getAttribute($this->foreignKey)][0] ?? null);
        }

        return $related;
    }

    protected function addConstraints(): void
    {
        $this->query->where($this->ownerKey, $this->parent->getAttribute($this->foreignKey));
    }
}
