<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * Par emitido no login e em cada refresh. O refresh token so aparece no corpo
 * para clientes nativos; clientes web o recebem em cookie HttpOnly (ADR 0001).
 */
final readonly class TokenPair
{
    public function __construct(
        #[\SensitiveParameter] public string $accessToken,
        public int $accessExpiresIn,
        #[\SensitiveParameter] public string $refreshToken,
        public int $refreshExpiresIn,
    ) {
    }

    /** @return array<string, string|int> corpo de "data" da resposta da API */
    public function toResponse(bool $includeRefreshToken): array
    {
        $body = ['token_type' => 'Bearer', 'access_token' => $this->accessToken, 'expires_in' => $this->accessExpiresIn];

        if ($includeRefreshToken) {
            $body['refresh_token'] = $this->refreshToken;
            $body['refresh_expires_in'] = $this->refreshExpiresIn;
        }

        return $body;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['accessToken' => '[oculto]', 'refreshToken' => '[oculto]'];
    }
}
