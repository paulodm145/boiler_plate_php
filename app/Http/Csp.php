<?php

namespace App\Http;

/**
 * Nonce de CSP da requisicao: o navegador so executa <script> com este valor
 * (SecurityHeaders manda script-src 'nonce-...' 'strict-dynamic'). Nas views:
 *
 *     <script nonce="<?= e(csp_nonce()) ?>" src="..."></script>
 */
final class Csp
{
    private static ?string $nonce = null;

    private function __construct()
    {
    }

    /** 128 bits aleatorios em base64, o mesmo durante toda a requisicao. */
    public static function nonce(): string
    {
        return self::$nonce ??= base64_encode(random_bytes(16));
    }

    /** So para testes. */
    public static function reset(): void
    {
        self::$nonce = null;
    }
}
