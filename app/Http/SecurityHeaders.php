<?php

namespace App\Http;

/**
 * Cabecalhos de seguranca de toda resposta do PHP. X-Frame-Options, nosniff
 * e Referrer-Policy ficam no .htaccess, porque valem tambem para os arquivos
 * estaticos. CSP de scripts com nonce (App\Http\Csp): so roda <script> com o
 * nonce da resposta, e nenhum handler inline (on*=) roda.
 */
final class SecurityHeaders
{
    private const CSP = "object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'";
    private const PERMISSIONS = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    private function __construct()
    {
    }

    public static function send(): void
    {
        if (headers_sent()) {
            return;
        }

        foreach (self::headersFor(self::isHttps(), Csp::nonce()) as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /** @return array<string, string> */
    public static function headersFor(bool $https, string $nonce): array
    {
        $headers = [
            // strict-dynamic: scripts carregados por um script com nonce tambem valem.
            'Content-Security-Policy' => "script-src 'nonce-" . $nonce . "' 'strict-dynamic'; " . self::CSP,
            'Permissions-Policy' => self::PERMISSIONS,
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];

        if ($https) {
            // Sem includeSubDomains/preload: o dominio pode ter subdominios sem HTTPS, e preload e dificil de desfazer.
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        return $headers;
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? null) == 443);
    }
}
