<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use App\Core\Config;
use App\Core\Jwt\Exception\JwtConfigurationException;

/**
 * Configuracao validada do JWT (config/jwt.php, que le o .env). Qualquer valor
 * ausente ou inseguro lanca JwtConfigurationException: sem config valida,
 * nenhum token e emitido nem aceito. Propriedades readonly uma a uma (e nao
 * readonly class) por causa do cache estatico de current().
 */
final class JwtConfig
{
    private static ?self $current = null;

    public const DEFAULT_ACCESS_TTL = 600;
    public const DEFAULT_REFRESH_TTL = 1209600;
    public const DEFAULT_LEEWAY = 30;
    private const MAX_LEEWAY = 300;

    public function __construct(
        public readonly Algorithm $algorithm,
        public readonly KeySet $keys,
        public readonly string $issuer,
        public readonly string $audience,
        public readonly int $accessTtl = self::DEFAULT_ACCESS_TTL,
        public readonly int $refreshTtl = self::DEFAULT_REFRESH_TTL,
        public readonly int $leeway = self::DEFAULT_LEEWAY,
    ) {
        if ($keys->active()->algorithm !== $algorithm) {
            throw new JwtConfigurationException('JWT: a chave ativa nao usa o algoritmo de JWT_ALGORITHM.');
        }

        if ($issuer === '' || $audience === '') {
            throw new JwtConfigurationException('JWT: defina JWT_ISSUER e JWT_AUDIENCE.');
        }

        if ($accessTtl < 1 || $refreshTtl < 1 || $refreshTtl <= $accessTtl) {
            throw new JwtConfigurationException('JWT: JWT_ACCESS_TTL e JWT_REFRESH_TTL devem ser positivos, com o refresh maior que o access.');
        }

        if ($leeway < 0 || $leeway > self::MAX_LEEWAY) {
            throw new JwtConfigurationException('JWT: JWT_LEEWAY deve ficar entre 0 e ' . self::MAX_LEEWAY . ' segundos.');
        }
    }

    /**
     * Config do app (config/jwt.php), carregada uma vez por requisicao. So e
     * chamada por quem precisa de token: o painel funciona sem JWT configurado.
     *
     * @throws JwtConfigurationException
     */
    public static function current(): self
    {
        return self::$current ??= self::fromArray((array) Config::get('jwt', []));
    }

    /** So para testes: fixa (ou limpa, com null) a config de current(). */
    public static function setCurrent(?self $config): void
    {
        self::$current = $config;
    }

    /** @param array<string, mixed> $config o array devolvido por config/jwt.php */
    public static function fromArray(#[\SensitiveParameter] array $config): self
    {
        $algorithm = Algorithm::tryFrom((string) ($config['algorithm'] ?? ''));

        if ($algorithm === null) {
            throw new JwtConfigurationException('JWT: JWT_ALGORITHM deve ser HS256 ou EdDSA.');
        }

        return new self(
            $algorithm,
            KeySet::parse((string) ($config['keys'] ?? ''), (string) ($config['active_kid'] ?? '')),
            trim((string) ($config['issuer'] ?? '')),
            trim((string) ($config['audience'] ?? '')),
            self::seconds($config, 'access_ttl', self::DEFAULT_ACCESS_TTL),
            self::seconds($config, 'refresh_ttl', self::DEFAULT_REFRESH_TTL),
            self::seconds($config, 'leeway', self::DEFAULT_LEEWAY),
        );
    }

    /** @param array<string, mixed> $config */
    private static function seconds(array $config, string $name, int $default): int
    {
        $value = $config[$name] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value) || preg_match('/^\d{1,9}$/D', $value) !== 1) {
            throw new JwtConfigurationException('JWT: ' . strtoupper('jwt_' . $name) . ' deve ser um numero inteiro de segundos.');
        }

        return (int) $value;
    }
}
