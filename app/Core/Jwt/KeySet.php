<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use App\Core\Jwt\Exception\JwtConfigurationException;
use InvalidArgumentException;

/**
 * Conjunto fixo de chaves, carregado da config. So a chave ativa assina; as
 * demais so verificam (rotacao, ADR 0001). O kid e apenas a chave de um array
 * em memoria: nunca vira caminho, SQL, URL ou comando.
 */
final class KeySet
{
    /** @var array<string, JwtKey> */
    private array $keys = [];

    /** @param list<JwtKey> $keys */
    public function __construct(array $keys, private readonly string $activeKid)
    {
        if ($keys === []) {
            throw new JwtConfigurationException('JWT: nenhuma chave configurada em JWT_KEYS.');
        }

        foreach ($keys as $key) {
            if (isset($this->keys[$key->kid])) {
                throw new JwtConfigurationException('JWT: kid repetido em JWT_KEYS: ' . $key->kid . '.');
            }

            $this->keys[$key->kid] = $key;
        }

        $active = $this->keys[$activeKid] ?? null;

        if ($active === null) {
            throw new JwtConfigurationException('JWT: JWT_ACTIVE_KID nao corresponde a nenhuma chave de JWT_KEYS.');
        }

        if (!$active->canSign()) {
            throw new JwtConfigurationException('JWT: a chave ativa ' . $activeKid . ' so tem a parte publica e nao assina.');
        }
    }

    /**
     * Le JWT_KEYS: "kid:ALG:base64url,kid:ALG:base64url".
     *
     * @throws JwtConfigurationException sem repetir o material na mensagem
     */
    public static function parse(#[\SensitiveParameter] string $keys, string $activeKid): self
    {
        $parsed = [];

        foreach (explode(',', $keys) as $position => $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            $parts = explode(':', $entry);

            if (count($parts) !== 3) {
                throw new JwtConfigurationException('JWT: a entrada ' . ($position + 1) . ' de JWT_KEYS nao esta no formato kid:ALG:chave.');
            }

            [$kid, $alg, $material] = $parts;
            $algorithm = Algorithm::tryFrom($alg);

            if ($algorithm === null) {
                throw new JwtConfigurationException('JWT: algoritmo nao suportado na entrada ' . ($position + 1) . ' de JWT_KEYS (use HS256 ou EdDSA).');
            }

            try {
                $bytes = Base64Url::decode($material);
            } catch (InvalidArgumentException) {
                throw new JwtConfigurationException('JWT: a chave da entrada ' . ($position + 1) . ' de JWT_KEYS nao e base64url valido.');
            }

            $parsed[] = new JwtKey($kid, $algorithm, $bytes);
        }

        return new self($parsed, $activeKid);
    }

    public function active(): JwtKey
    {
        return $this->keys[$this->activeKid];
    }

    /** Busca pelo kid ja validado por regex; formato invalido nem chega ao array. */
    public function find(mixed $kid): ?JwtKey
    {
        if (!JwtKey::isValidKid($kid)) {
            return null;
        }

        return $this->keys[$kid] ?? null;
    }
}
