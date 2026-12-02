<?php

declare(strict_types=1);

namespace App\Core\Jwt\Exception;

/** Token com assinatura valida, mas vencido: uso normal do cliente, log em info. */
final class ExpiredTokenException extends InvalidTokenException
{
    public function logLevel(): string
    {
        return 'info';
    }
}
