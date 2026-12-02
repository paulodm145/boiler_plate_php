<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Base de toda falha de autenticacao (token invalido, expirado, revogado...).
 * Quem captura responde 401 generico; o motivo real vai so para o log.
 * Erro de configuracao NAO estende esta classe: ele vira 500, nunca 401.
 */
class AuthenticationException extends RuntimeException
{
}
