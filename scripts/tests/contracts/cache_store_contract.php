<?php

declare(strict_types=1);

use App\Cache\CacheStore;

/**
 * Casos que todo CacheStore cumpre (banco hoje, Redis depois). O store guarda
 * texto (JSON montado pela fachada); $makeStore() devolve um store sobre um
 * backend vazio. $expire($store, $key) forca a chave a vencer agora.
 * $nativeExpiry: o backend apaga vencidas sozinho (Redis), e pruneExpired devolve 0.
 */
function cacheStoreContract(string $label, callable $makeStore, callable $expire, bool $nativeExpiry = false): void
{
    it("{$label}: put e get devolvem o texto gravado; chave ausente e null", function () use ($makeStore): void {
        /** @var CacheStore $store */
        $store = $makeStore();
        $store->put('a', '{"x":1}', 60);

        assertSame('{"x":1}', $store->get('a'));
        assertSame(null, $store->get('nao-existe'));
    });

    it("{$label}: put sem expiracao e sobrescrita", function () use ($makeStore): void {
        $store = $makeStore();
        $store->put('a', '1', null);
        $store->put('a', '2', null);

        assertSame('2', $store->get('a'));
    });

    it("{$label}: chave vencida some do get", function () use ($makeStore, $expire): void {
        $store = $makeStore();
        $store->put('a', '1', 60);
        $expire($store, 'a');

        assertSame(null, $store->get('a'));
    });

    it("{$label}: add so grava se nao existir ou se venceu", function () use ($makeStore, $expire): void {
        $store = $makeStore();

        assertTrue($store->add('a', '1', 60), 'nova');
        assertFalse($store->add('a', '2', 60), 'ja existe');
        assertSame('1', $store->get('a'));

        $expire($store, 'a');
        assertTrue($store->add('a', '3', 60), 'vencida conta como inexistente');
        assertSame('3', $store->get('a'));
    });

    it("{$label}: increment e atomico, cria a chave e recomeca se venceu", function () use ($makeStore, $expire): void {
        $store = $makeStore();

        assertSame(1, $store->increment('n', 1));
        assertSame(3, $store->increment('n', 2));
        assertSame('3', $store->get('n'));

        $expire($store, 'n');
        assertSame(5, $store->increment('n', 5));
    });

    it("{$label}: forget apaga e diz se havia algo", function () use ($makeStore): void {
        $store = $makeStore();
        $store->put('a', '1', null);

        assertTrue($store->forget('a'));
        assertFalse($store->forget('a'));
        assertSame(null, $store->get('a'));
    });

    it("{$label}: pruneExpired apaga so as vencidas e conta", function () use ($makeStore, $expire, $nativeExpiry): void {
        $store = $makeStore();
        $store->put('velha1', '1', 60);
        $store->put('velha2', '1', 60);
        $store->put('nova', '1', 60);
        $store->put('eterna', '1', null);
        $expire($store, 'velha1');
        $expire($store, 'velha2');

        assertSame($nativeExpiry ? 0 : 2, $store->pruneExpired());
        assertSame(null, $store->get('velha1'));
        assertSame('1', $store->get('nova'));
        assertSame('1', $store->get('eterna'));
    });
}
