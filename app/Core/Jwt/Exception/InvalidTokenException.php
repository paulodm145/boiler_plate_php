<?php

declare(strict_types=1);

namespace App\Core\Jwt\Exception;

use App\Core\AuthenticationException;

/**
 * Token rejeitado. A mensagem e o motivo interno (vai para o log, nunca para a
 * resposta). kid e jti acompanham quando ja foram lidos e validados; o token,
 * a assinatura e a chave nunca entram aqui.
 */
class InvalidTokenException extends AuthenticationException
{
    public function __construct(
        string $reason,
        private readonly ?string $kid = null,
        private readonly ?string $jti = null,
    ) {
        parent::__construct($reason);
    }

    public function reason(): string
    {
        return $this->getMessage();
    }

    public function kid(): ?string
    {
        return $this->kid;
    }

    public function jti(): ?string
    {
        return $this->jti;
    }

    /** Nivel do log (ADR 0001): warning para tudo que sugere ataque ou erro. */
    public function logLevel(): string
    {
        return 'warning';
    }

    /** @return array<string, string> contexto seguro para o Logger */
    public function logContext(): array
    {
        return array_filter(
            ['reason' => $this->reason(), 'kid' => $this->kid, 'jti' => $this->jti],
            static fn (?string $value): bool => $value !== null
        );
    }
}
