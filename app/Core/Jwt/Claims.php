<?php

declare(strict_types=1);

namespace App\Core\Jwt;

use InvalidArgumentException;

/**
 * Claims de um access token. Payload minimo (ADR 0001, LGPD): iss, sub (uuid
 * do usuario), aud, exp, iat, nbf, jti, ver e scope. Nada de nome, e-mail ou
 * documento: o payload e so codificado, qualquer um le.
 */
final readonly class Claims
{
    public const JTI_PATTERN = '/^[a-f0-9]{32}$/D';
    private const SCOPE_PATTERN = '/^[\x21\x23-\x5B\x5D-\x7E]+$/D';   // scope-token da RFC 6749

    /**
     * @param list<string> $audience
     * @param list<string> $scopes
     */
    public function __construct(
        public string $issuer,
        public string $subject,
        public array $audience,
        public int $expiresAt,
        public int $issuedAt,
        public ?int $notBefore,
        public string $id,
        public int $tokenVersion,
        public array $scopes = [],
    ) {
        if ($issuer === '' || $subject === '' || $audience === [] || !array_is_list($audience)) {
            throw new InvalidArgumentException('Claims: iss, sub e aud sao obrigatorios.');
        }

        foreach ($audience as $item) {
            if (!is_string($item) || $item === '') {
                throw new InvalidArgumentException('Claims: aud deve conter apenas textos.');
            }
        }

        if (preg_match(self::JTI_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Claims: jti deve ter 32 caracteres hexadecimais.');
        }

        if ($issuedAt < 0 || $expiresAt <= $issuedAt || ($notBefore !== null && $notBefore < 0) || $tokenVersion < 0) {
            throw new InvalidArgumentException('Claims: tempos ou versao invalidos.');
        }

        if (!array_is_list($scopes)) {
            throw new InvalidArgumentException('Claims: scopes deve ser uma lista.');
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope) || preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
                throw new InvalidArgumentException('Claims: escopo invalido.');
            }
        }
    }

    /**
     * Claims de um access token novo: iat = agora, exp = agora + JWT_ACCESS_TTL,
     * jti aleatorio de 128 bits.
     *
     * @param list<string> $scopes
     */
    public static function issue(JwtConfig $config, int $now, string $subject, int $tokenVersion, array $scopes = []): self
    {
        return new self(
            $config->issuer,
            $subject,
            [$config->audience],
            $now + $config->accessTtl,
            $now,
            null,
            bin2hex(random_bytes(16)),
            $tokenVersion,
            $scopes,
        );
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** @return array<string, mixed> payload do JWT, so com as claims do ADR */
    public function toPayload(): array
    {
        $payload = [
            'iss' => $this->issuer,
            'sub' => $this->subject,
            'aud' => count($this->audience) === 1 ? $this->audience[0] : $this->audience,
            'exp' => $this->expiresAt,
            'iat' => $this->issuedAt,
        ];

        if ($this->notBefore !== null) {
            $payload['nbf'] = $this->notBefore;
        }

        $payload['jti'] = $this->id;
        $payload['ver'] = $this->tokenVersion;

        if ($this->scopes !== []) {
            $payload['scope'] = implode(' ', $this->scopes);
        }

        return $payload;
    }
}
