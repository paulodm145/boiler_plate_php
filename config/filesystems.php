<?php

use App\Core\Env;

$root = dirname(__DIR__);

return [
    // Disco usado quando o codigo nao diz qual (Storage::disk()).
    'default' => trim((string) Env::get('FILESYSTEM_DISK', 'local')) ?: 'local',

    // Onde o UploadService(async: true) deixa o arquivo ate o worker copiar.
    'staging' => 'local',

    // Nome do disco => config. O nome e gravado na linha junto com o caminho:
    // trocar o nome de um disco em uso deixa as linhas antigas apontando para nada.
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => $root . '/storage/uploads',
        ],

        // Amazon S3 ou compativel (MinIO, Cloudflare R2, Wasabi, DigitalOcean Spaces).
        // Bucket privado; o navegador recebe pelo FileResponse ou por link assinado.
        's3' => [
            'driver' => 's3',
            'key' => (string) Env::get('AWS_ACCESS_KEY_ID', ''),
            'secret' => (string) Env::get('AWS_SECRET_ACCESS_KEY', ''),
            'token' => (string) Env::get('AWS_SESSION_TOKEN', ''),
            'region' => (string) Env::get('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket' => (string) Env::get('AWS_BUCKET', ''),
            // Vazio = AWS. Compativel: a URL do servico (ex.: https://<conta>.r2.cloudflarestorage.com).
            'endpoint' => (string) Env::get('AWS_ENDPOINT', ''),
            // true para MinIO e servicos sem bucket no host.
            'use_path_style_endpoint' => Env::get('AWS_USE_PATH_STYLE_ENDPOINT', 'false') === 'true',
            // Pasta dentro do bucket (vazio = raiz), para varias aplicacoes no mesmo bucket.
            'root' => trim((string) Env::get('AWS_ROOT', ''), '/'),
            // Acima disto (bytes) o envio vai em partes de multipart_part_size (minimo do S3: 5 MB).
            'multipart_threshold' => (int) Env::get('AWS_MULTIPART_THRESHOLD', (string) (64 * 1024 * 1024)),
            'multipart_part_size' => max(5 * 1024 * 1024, (int) Env::get('AWS_MULTIPART_PART_SIZE', (string) (16 * 1024 * 1024))),
            // AES256 ou aws:kms; vazio = padrao do bucket.
            'sse' => (string) Env::get('AWS_SSE', ''),
        ],

        // Google Drive: arquivos dentro da pasta folder_id (pastas espelham o caminho).
        'google' => [
            'driver' => 'google',
            // service_account (JSON da conta de servico; compartilhe a pasta com o e-mail dela)
            // ou oauth (conta Google; refresh token gerado por scripts/drive-authorize.php).
            'auth' => trim((string) Env::get('GOOGLE_DRIVE_AUTH', 'service_account')),
            // Caminho do JSON, absoluto ou relativo ao projeto, fora do docroot (ex.: storage/credentials/google.json).
            'credentials' => (string) Env::get('GOOGLE_DRIVE_CREDENTIALS', ''),
            'client_id' => (string) Env::get('GOOGLE_DRIVE_CLIENT_ID', ''),
            'client_secret' => (string) Env::get('GOOGLE_DRIVE_CLIENT_SECRET', ''),
            'refresh_token' => (string) Env::get('GOOGLE_DRIVE_REFRESH_TOKEN', ''),
            // Vazio: "drive" com conta de servico, "drive.file" com OAuth.
            'scope' => (string) Env::get('GOOGLE_DRIVE_SCOPE', ''),
            'folder_id' => (string) Env::get('GOOGLE_DRIVE_FOLDER_ID', ''),
            // Id do Drive compartilhado onde a pasta esta (vazio = Meu Drive).
            'shared_drive_id' => (string) Env::get('GOOGLE_DRIVE_SHARED_DRIVE_ID', ''),
            // true = delete manda para a lixeira; false = apaga de vez.
            'trash' => Env::get('GOOGLE_DRIVE_TRASH', 'false') === 'true',
            'resumable_threshold' => 5 * 1024 * 1024,
            // Multiplo de 256 KB (exigencia da API).
            'chunk_size' => max(1, intdiv((int) Env::get('GOOGLE_DRIVE_CHUNK_SIZE', (string) (8 * 1024 * 1024)), 262144)) * 262144,
        ],
    ],
];
