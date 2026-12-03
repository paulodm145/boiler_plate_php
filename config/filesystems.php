<?php

use App\Core\Env;

$root = dirname(__DIR__);

return [
    // Disco usado quando o codigo nao diz qual (Storage::disk()).
    'default' => trim((string) Env::get('FILESYSTEM_DISK', 'local')) ?: 'local',

    // Nome do disco => config. O nome e gravado na linha junto com o caminho:
    // trocar o nome de um disco em uso deixa as linhas antigas apontando para nada.
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => $root . '/storage/uploads',
        ],
    ],
];
