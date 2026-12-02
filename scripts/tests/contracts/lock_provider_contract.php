<?php

declare(strict_types=1);

use App\Lock\LockProvider;

/**
 * Casos que todo LockProvider precisa cumprir (banco hoje, Redis depois).
 * $makeProvider() devolve um provider numa sessao NOVA a cada chamada: dois
 * providers simulam dois processos.
 */
function lockProviderContract(string $label, callable $makeProvider): void
{
    $name = static fn (): string => 'contract-' . bin2hex(random_bytes(6));

    it("{$label}: acquire devolve token e outro processo nao pega o mesmo nome", function () use ($makeProvider, $name): void {
        /** @var LockProvider $a */
        $a = $makeProvider();
        $b = $makeProvider();
        $lock = $name();

        $token = $a->acquire($lock, 30);
        assertTrue(is_string($token) && $token !== '', 'token');
        assertSame(null, $b->acquire($lock, 30));
        $a->release($lock, $token);
    });

    it("{$label}: release com o token certo libera para outro processo", function () use ($makeProvider, $name): void {
        $a = $makeProvider();
        $b = $makeProvider();
        $lock = $name();

        $token = $a->acquire($lock, 30);
        assertTrue($a->release($lock, $token));
        $other = $b->acquire($lock, 30);
        assertTrue(is_string($other));
        $b->release($lock, $other);
    });

    it("{$label}: release com token errado nao libera", function () use ($makeProvider, $name): void {
        $a = $makeProvider();
        $b = $makeProvider();
        $lock = $name();

        $token = $a->acquire($lock, 30);
        assertFalse($a->release($lock, 'token-de-outro'));
        assertSame(null, $b->acquire($lock, 30), 'continua preso');
        $a->release($lock, $token);
    });

    it("{$label}: o mesmo processo nao pega duas vezes o mesmo nome (nao reentrante)", function () use ($makeProvider, $name): void {
        $a = $makeProvider();
        $lock = $name();

        $token = $a->acquire($lock, 30);
        assertSame(null, $a->acquire($lock, 30));
        $a->release($lock, $token);
    });

    it("{$label}: nomes diferentes sao independentes", function () use ($makeProvider, $name): void {
        $a = $makeProvider();
        $b = $makeProvider();
        $first = $name();
        $second = $name();

        $token = $a->acquire($first, 30);
        $other = $b->acquire($second, 30);
        assertTrue(is_string($token) && is_string($other));
        $a->release($first, $token);
        $b->release($second, $other);
    });

    it("{$label}: nome longo (120 caracteres) funciona", function () use ($makeProvider): void {
        $a = $makeProvider();
        $b = $makeProvider();
        $lock = str_repeat('x', 110) . bin2hex(random_bytes(5));

        $token = $a->acquire($lock, 30);
        assertTrue(is_string($token));
        assertSame(null, $b->acquire($lock, 30));
        assertTrue($a->release($lock, $token));
    });
}
