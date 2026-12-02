<?php

declare(strict_types=1);

namespace App\Core\Jwt;

/**
 * Emite access tokens (JWS compacto) sempre com a chave ativa do KeySet.
 * O header e fixo: {"alg", "typ": "at+jwt", "kid"}; nao ha header customizado.
 */
final class JwtEncoder
{
    public function __construct(private readonly JwtConfig $config)
    {
    }

    public function encode(Claims $claims): string
    {
        $key = $this->config->keys->active();
        $header = ['alg' => $key->algorithm->value, 'typ' => TokenType::ACCESS->value, 'kid' => $key->kid];

        $signingInput = self::segment($header) . '.' . self::segment($claims->toPayload());

        return $signingInput . '.' . Base64Url::encode(self::sign($key, $signingInput));
    }

    private static function sign(JwtKey $key, string $signingInput): string
    {
        return match ($key->algorithm) {
            Algorithm::HS256 => hash_hmac('sha256', $signingInput, $key->hmacSecret(), true),
            Algorithm::ED_DSA => sodium_crypto_sign_detached($signingInput, $key->signingKey()),
        };
    }

    /** @param array<string, mixed> $data */
    private static function segment(array $data): string
    {
        return Base64Url::encode(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
