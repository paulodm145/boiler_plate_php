<?php

declare(strict_types=1);

use App\Core\Env;

// Autenticacao da API (docs/adr/0001-autenticacao-jwt.md). Os valores sao
// validados por App\Core\Jwt\JwtConfig::fromArray(): chave fraca, kid ativo
// inexistente ou TTL invalido derrubam a API com 500, nunca aceitam token.
// Gere chaves com: php scripts/jwt_generate_key.php [HS256|EdDSA]
return [
    'algorithm' => Env::get('JWT_ALGORITHM', 'HS256'),
    'active_kid' => Env::get('JWT_ACTIVE_KID', ''),
    'keys' => Env::get('JWT_KEYS', ''),
    'issuer' => Env::get('JWT_ISSUER', Env::get('APP_URL', '')),
    'audience' => Env::get('JWT_AUDIENCE', ''),
    'access_ttl' => Env::get('JWT_ACCESS_TTL', ''),
    'refresh_ttl' => Env::get('JWT_REFRESH_TTL', ''),
    'leeway' => Env::get('JWT_LEEWAY', ''),
];
