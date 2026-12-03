<?php

namespace App\Http\Client;

use RuntimeException;

/** Falha de rede (sem resposta HTTP). A mensagem nunca traz query string nem cabecalhos. */
final class HttpException extends RuntimeException
{
}
