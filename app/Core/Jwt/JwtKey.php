<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use App\Core\Jwt\Exception\JwtConfigurationException;
use LogicException;

/**
 * Uma chave com UM algoritmo fixo. HS256: segredo de 32+ bytes. EdDSA: chave
 * secreta Ed25519 de 64 bytes (assina e verifica) ou publica de 32 (so verifica).
 * O material nunca aparece em var_dump/print_r nem pode ser serializado.
 */
final readonly class JwtKey
{
    public const KID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';
    public const HS256_MIN_BYTES = 32;

    public function __construct(
        public string $kid,
        public Algorithm $algorithm,
        #[\SensitiveParameter] private string $material,
    ) {
        if (!self::isValidKid($kid)) {
            throw new JwtConfigurationException('JWT: kid invalido (use 1 a 64 caracteres A-Z, a-z, 0-9, _ ou -).');
        }

        match ($algorithm) {
            Algorithm::HS256 => self::assertHmacSecret($kid, $material),
            Algorithm::ED_DSA => self::assertEd25519Key($kid, $material),
        };
    }

    public static function isValidKid(mixed $kid): bool
    {
        return is_string($kid) && preg_match(self::KID_PATTERN, $kid) === 1;
    }

    /** HS256 sempre assina; EdDSA so com a chave secreta. */
    public function canSign(): bool
    {
        return $this->algorithm === Algorithm::HS256 || strlen($this->material) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES;
    }

    public function hmacSecret(): string
    {
        if ($this->algorithm !== Algorithm::HS256) {
            throw new LogicException('JWT: a chave ' . $this->kid . ' nao e HS256.');
        }

        return $this->material;
    }

    public function signingKey(): string
    {
        if ($this->algorithm !== Algorithm::ED_DSA || !$this->canSign()) {
            throw new LogicException('JWT: a chave ' . $this->kid . ' nao assina EdDSA.');
        }

        return $this->material;
    }

    public function publicKey(): string
    {
        if ($this->algorithm !== Algorithm::ED_DSA) {
            throw new LogicException('JWT: a chave ' . $this->kid . ' nao e EdDSA.');
        }

        return strlen($this->material) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            ? $this->material
            : sodium_crypto_sign_publickey_from_secretkey($this->material);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['kid' => $this->kid, 'algorithm' => $this->algorithm->value, 'material' => '[oculto]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('JWT: chaves nao podem ser serializadas.');
    }

    private static function assertHmacSecret(string $kid, #[\SensitiveParameter] string $secret): void
    {
        if (strlen($secret) < self::HS256_MIN_BYTES) {
            throw new JwtConfigurationException(
                'JWT: a chave HS256 ' . $kid . ' tem menos de ' . self::HS256_MIN_BYTES . ' bytes. Gere outra com scripts/jwt_generate_key.php.'
            );
        }
    }

    private static function assertEd25519Key(string $kid, #[\SensitiveParameter] string $key): void
    {
        $length = strlen($key);

        if ($length === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return;
        }

        if ($length !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new JwtConfigurationException('JWT: a chave EdDSA ' . $kid . ' precisa ter 64 bytes (secreta) ou 32 (publica).');
        }

        // A chave secreta do libsodium e semente (32) + publica (32): a publica
        // derivada da semente tem de bater, senao a chave esta corrompida.
        $keypair = sodium_crypto_sign_seed_keypair(substr($key, 0, 32));
        $consistent = hash_equals(sodium_crypto_sign_secretkey($keypair), $key);
        sodium_memzero($keypair);

        if (!$consistent) {
            throw new JwtConfigurationException('JWT: a chave EdDSA ' . $kid . ' esta corrompida.');
        }
    }
}
