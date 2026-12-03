<?php

namespace App\Http\Client;

/** Quem fala com a rede. CurlTransport em producao, FakeTransport nos testes. */
interface Transport
{
    /** @throws HttpException quando nao houve resposta HTTP */
    public function send(HttpRequest $request): HttpResponse;
}
