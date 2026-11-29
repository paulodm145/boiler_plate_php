<?php

namespace App\Controllers\Api\V1;

use App\Core\Env;
use App\Http\Api\ApiResponse;

/** GET /api/v1/status: publico, para monitoramento e para conferir a versao. */
class StatusController
{
    public function show(): void
    {
        ApiResponse::ok([
            'name' => (string) (Env::get('APP_NAME') ?: 'App'),
            'version' => '1',
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }
}
