<?php

namespace App\Core;

use LogicException;

/**
 * Relacao carregada sob demanda num model que veio de uma lista (N+1), fora
 * de producao. Veja Model::preventLazyLoading() e QueryBuilder::with().
 */
final class LazyLoadingException extends LogicException
{
    public static function for(Model $model, string $relation): self
    {
        $class = get_class($model);

        return new self(
            "N+1: {$class}::{$relation} foi carregada sob demanda num model que veio de uma lista. "
            . "Carregue antes com ->with('{$relation}') na consulta."
        );
    }
}
