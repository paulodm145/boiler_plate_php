<?php

namespace App\Http\Requests;

/** Edicao: precisa do uuid para voltar ao formulario certo. */
final class UpdateClientRequest extends ClientRequest
{
    public function __construct(private readonly string $clientUuid)
    {
    }

    public function redirectTo(): string
    {
        return '/admin/clients/' . $this->clientUuid . '/edit';
    }
}
