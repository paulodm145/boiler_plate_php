<?php

declare(strict_types=1);

namespace App\Core\Jwt;

/** Valor do header "typ". Access token: "at+jwt" (RFC 9068). */
enum TokenType: string
{
    case ACCESS = 'at+jwt';

    /**
     * Compara com o "typ" recebido: sem diferenciar maiusculas e aceitando o
     * prefixo "application/" (RFC 7515, secao 4.1.9).
     */
    public function matches(mixed $typ): bool
    {
        if (!is_string($typ)) {
            return false;
        }

        $typ = strtolower($typ);

        return $typ === $this->value || $typ === 'application/' . $this->value;
    }
}
