<?php

namespace App\Cache;

/**
 * Contrato de armazenamento do cache (spec de drivers). O store guarda texto
 * (JSON montado pela fachada Cache); prefixo, remember e pull ficam na fachada.
 */
interface CacheStore
{
    /** Texto gravado, ou null se nao existe ou expirou. */
    public function get(string $key): ?string;

    /** $seconds null = sem expiracao. */
    public function put(string $key, string $encodedValue, ?int $seconds): void;

    /** Grava so se nao existir ou se estiver expirado. true se gravou. */
    public function add(string $key, string $encodedValue, ?int $seconds): bool;

    /** Atomico. Cria com $by se nao existir (ou se expirou, e entao sem expiracao). Devolve o valor novo. */
    public function increment(string $key, int $by): int;

    /** true se havia algo para apagar. */
    public function forget(string $key): bool;

    /** Apaga os expirados e devolve quantos. Backend com expiracao nativa devolve 0. */
    public function pruneExpired(): int;
}
