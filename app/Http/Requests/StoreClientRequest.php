<?php

namespace App\Http\Requests;

final class StoreClientRequest extends ClientRequest
{
    public function redirectTo(): string
    {
        return '/admin/clients/create';
    }
}
