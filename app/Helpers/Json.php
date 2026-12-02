<?php

namespace App\Helpers;

use InvalidArgumentException;
use JsonException;

/**
 * JSON so com dados simples (escalares e arrays), para o que sai do processo e
 * volta depois (cache, payload de job). Objeto nunca entra: o caminho de volta
 * e json_decode, nunca unserialize(), entao ninguem injeta objeto PHP pelo banco.
 */
final class Json
{
    private function __construct()
    {
    }

    /** Lanca InvalidArgumentException se houver objeto ou recurso em qualquer nivel. */
    public static function assertPlain(mixed $value, string $path = 'valor'): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::assertPlain($item, $path . '.' . $key);
            }

            return;
        }

        if ($value === null || is_scalar($value)) {
            return;
        }

        throw new InvalidArgumentException(
            'So escalares e arrays podem ser gravados (' . $path . ' e ' . get_debug_type($value) . ').'
        );
    }

    public static function encode(mixed $value): string
    {
        self::assertPlain($value);

        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Valor nao pode ser convertido para JSON: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /** Decodifica para arrays associativos; JSON invalido lanca JsonException. */
    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
