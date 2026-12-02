<?php

namespace App\Lock;

/**
 * Contrato de lock distribuido (spec de drivers). Banco hoje; Redis depois.
 * Locks nao sao reentrantes: o mesmo processo pedindo o mesmo nome recebe null.
 */
interface LockProvider
{
    /**
     * Token do dono se conseguiu, null se ocupado.
     * $ttlSeconds: tempo maximo do lock se o processo morrer sem liberar
     * (o banco ignora: o lock de sessao some quando a conexao cai).
     */
    public function acquire(string $name, int $ttlSeconds): ?string;

    /** Libera so se o token ainda for o dono. true se liberou. */
    public function release(string $name, string $token): bool;
}
