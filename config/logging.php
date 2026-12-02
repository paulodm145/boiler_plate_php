<?php

use App\Core\Env;

// Log em storage/logs/app-AAAA-MM-DD.log (data UTC).
return [
    // debug|info|warning|error|critical; padrao debug com APP_DEBUG=true, senao warning.
    'level' => strtolower((string) (Env::get('LOG_LEVEL', '') ?: (Env::get('APP_DEBUG') === 'true' ? 'debug' : 'warning'))),
    'retention_days' => (int) (Env::get('LOG_RETENTION_DAYS', '14') ?: 14),
];
