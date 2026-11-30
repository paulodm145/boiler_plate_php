<?php

namespace App\Http;

use App\Core\ErrorPage;

/**
 * Redirecionamento depois de um POST: 303 para o navegador; para um pedido AJAX
 * (formulario data-ajax, fetch), {"redirect": "/caminho"} com 200 -- o fetch
 * seguiria o 303 sozinho e a pagina intermediaria consumiria o Flash.
 */
final class Redirect
{
    private function __construct()
    {
    }

    public static function to(string $path, int $status = 303): void
    {
        if (ErrorPage::wantsJson($_SERVER, headers_list())) {
            JsonResponse::send(['redirect' => $path]);

            return;
        }

        http_response_code($status);

        if (!headers_sent()) {
            header('Location: ' . $path);
        }
    }
}
