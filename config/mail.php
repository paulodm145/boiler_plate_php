<?php

use App\Core\Env;

return [
    // smtp (envia) ou log (grava em storage/logs). Vazio = smtp se houver
    // servidor configurado (aqui ou na tela Configuracoes), senao log.
    'transport' => strtolower(trim((string) Env::get('MAIL_TRANSPORT', ''))),

    // SMTP do servidor: cada campo preenchido tem prioridade sobre a tela
    // Configuracoes. A senha so vale junto com o host (ver App\Mail\SmtpConfig).
    // Vazio = a tela decide.
    'smtp' => [
        'host' => (string) Env::get('SMTP_HOST', ''),
        'port' => (string) Env::get('SMTP_PORT', ''),
        'encryption' => (string) Env::get('SMTP_ENCRYPTION', ''),
        'username' => (string) Env::get('SMTP_USERNAME', ''),
        'password' => (string) Env::get('SMTP_PASSWORD', ''),
        'from_address' => (string) Env::get('SMTP_FROM_ADDRESS', ''),
        'from_name' => (string) Env::get('SMTP_FROM_NAME', ''),
    ],
];
