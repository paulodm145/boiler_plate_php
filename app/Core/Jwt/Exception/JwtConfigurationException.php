<?php

declare(strict_types=1);

namespace App\Core\Jwt\Exception;

use RuntimeException;

/**
 * Configuracao do JWT ausente ou insegura (chave fraca, kid ativo inexistente...).
 * Estende RuntimeException, e nao AuthenticationException, de proposito: deve
 * virar 500 com log critical, nunca um 401 que esconde o problema.
 * A mensagem nunca contem o material da chave.
 */
final class JwtConfigurationException extends RuntimeException
{
}
