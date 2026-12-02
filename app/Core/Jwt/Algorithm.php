<?php

declare(strict_types=1);

namespace App\Core\Jwt;

/**
 * Algoritmos aceitos. O algoritmo de um token e sempre o da CHAVE (JwtKey);
 * o "alg" do header so e comparado com ele, nunca usado para escolher a funcao.
 */
enum Algorithm: string
{
    case HS256 = 'HS256';
    case ED_DSA = 'EdDSA';
}
