<?php

namespace App\Core\Relations;

class HasOne extends HasMany
{
    public function getResults()
    {
        return $this->first();
    }

    protected function match(array $matches)
    {
        return $matches[0] ?? null;
    }
}
