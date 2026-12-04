<?php

// Servidor do teste do CurlTransport (php -S 127.0.0.1:<porta> este-arquivo).
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('X-Server: teste');

if ($path === '/echo') {
    echo strlen((string) file_get_contents('php://input'));
} elseif ($path === '/content-type') {
    echo ($_SERVER['CONTENT_TYPE'] ?? '') . '|' . strlen((string) file_get_contents('php://input'));
} elseif ($path === '/agent') {
    echo $_SERVER['HTTP_USER_AGENT'] ?? '';
} elseif ($path === '/slow') {
    sleep(3);
    echo 'tarde';
} elseif ($path === '/bytes') {
    header('Content-Length: 5');
    echo $_SERVER['REQUEST_METHOD'] === 'HEAD' ? '' : '12345';
} else {
    http_response_code(404);
    echo 'nao achei';
}
