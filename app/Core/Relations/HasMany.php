<?php

namespace App\Core\Relations;

use App\Core\Model;

class HasMany extends Relation
{
    public function __construct(
        string $relatedClass,
        Model $parent,
        protected string $foreignKey,
        protected string $localKey
    ) {
        parent::__construct($relatedClass, $parent);
    }

    public function getResults()
    {
        return $this->get();
    }

    public function eagerLoad(array $parents, string $name): array
    {
        $keys = self::keys($parents, $this->localKey);
        $related = $keys === [] ? [] : $this->query->whereIn($this->foreignKey, $keys)->get();
        $groups = self::groupBy($related, $this->foreignKey);

        foreach ($parents as $parent) {
            $matches = $groups[(string) $parent->getAttribute($this->localKey)] ?? [];
            $parent->setRelation($name, $this->match($matches));
        }

        return $related;
    }

    /** hasMany: a lista; hasOne: o primeiro ou null. */
    protected function match(array $matches)
    {
        return $matches;
    }

    protected function addConstraints(): void
    {
        $this->query->where($this->foreignKey, $this->parent->getAttribute($this->localKey));
    }
}
