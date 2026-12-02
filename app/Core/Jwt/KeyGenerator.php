<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use App\Core\Jwt\Exception\JwtConfigurationException;

/**
 * Gera chaves novas no formato de JWT_KEYS ("kid:ALG:base64url"), com entropia
 * de random_bytes/libsodium. HS256: 32 bytes aleatorios (o minimo do ADR 0001).
 * EdDSA: par Ed25519; a entrada secreta assina, a publica so verifica.
 */
final class KeyGenerator
{
    public const HS256_BYTES = 32;

    private function __construct()
    {
    }

    /**
     * @return array{kid: string, algorithm: Algorithm, entry: string, public_entry: ?string}
     *         entry vai em JWT_KEYS do servidor que assina; public_entry (so EdDSA)
     *         serve para quem apenas verifica.
     */
    public static function generate(Algorithm $algorithm, ?string $kid = null): array
    {
        $kid ??= self::defaultKid();

        if (!JwtKey::isValidKid($kid)) {
            throw new JwtConfigurationException('JWT: kid invalido (use 1 a 64 caracteres A-Z, a-z, 0-9, _ ou -).');
        }

        return match ($algorithm) {
            Algorithm::HS256 => self::hs256($kid),
            Algorithm::ED_DSA => self::ed25519($kid),
        };
    }

    /** kid padrao: data UTC + sufixo aleatorio, ex.: 20261202-a1b2c3. */
    public static function defaultKid(): string
    {
        return gmdate('Ymd') . '-' . bin2hex(random_bytes(3));
    }

    private static function hs256(string $kid): array
    {
        $secret = random_bytes(self::HS256_BYTES);
        $entry = $kid . ':' . Algorithm::HS256->value . ':' . Base64Url::encode($secret);
        sodium_memzero($secret);

        return ['kid' => $kid, 'algorithm' => Algorithm::HS256, 'entry' => $entry, 'public_entry' => null];
    }

    private static function ed25519(string $kid): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);

        $prefix = $kid . ':' . Algorithm::ED_DSA->value . ':';
        $result = [
            'kid' => $kid,
            'algorithm' => Algorithm::ED_DSA,
            'entry' => $prefix . Base64Url::encode($secret),
            'public_entry' => $prefix . Base64Url::encode($public),
        ];

        sodium_memzero($secret);
        sodium_memzero($keypair);

        return $result;
    }
}
