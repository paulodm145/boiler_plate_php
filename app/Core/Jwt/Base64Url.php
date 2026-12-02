<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use InvalidArgumentException;

/**
 * Base64url sem padding (RFC 7515, secao 2), com decodificacao estrita:
 * so o alfabeto [A-Za-z0-9_-], sem "=", sem vazio, sem comprimento impossivel
 * e sem forma nao canonica (bits de sobra no ultimo caractere), para que um
 * mesmo valor tenha uma unica representacao.
 */
final class Base64Url
{
    private function __construct()
    {
    }

    public static function encode(#[\SensitiveParameter] string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @throws InvalidArgumentException sem repetir o valor recebido na mensagem */
    public static function decode(#[\SensitiveParameter] string $encoded): string
    {
        if ($encoded === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) !== 1) {
            throw new InvalidArgumentException('base64url: caracteres invalidos ou vazio');
        }

        $remainder = strlen($encoded) % 4;

        if ($remainder === 1) {
            throw new InvalidArgumentException('base64url: comprimento invalido');
        }

        $padded = strtr($encoded, '-_', '+/') . ($remainder === 0 ? '' : str_repeat('=', 4 - $remainder));
        $decoded = base64_decode($padded, true);

        if ($decoded === false || self::encode($decoded) !== $encoded) {
            throw new InvalidArgumentException('base64url: forma nao canonica');
        }

        return $decoded;
    }
}
