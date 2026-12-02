<?php

declare(strict_types=1);

/*
 * Gera uma chave nova para o JWT da API e imprime as linhas do .env
 * (docs/adr/0001-autenticacao-jwt.md). Nao grava nada: copie a saida.
 *
 *   php scripts/jwt_generate_key.php              # HS256 (padrao)
 *   php scripts/jwt_generate_key.php EdDSA        # par Ed25519
 *   php scripts/jwt_generate_key.php HS256 --kid=2026-12
 */

use App\Core\Autoloader;
use App\Core\Jwt\Algorithm;
use App\Core\Jwt\Exception\JwtConfigurationException;
use App\Core\Jwt\KeyGenerator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$rootPath = dirname(__DIR__);

require_once $rootPath . '/app/Core/Autoloader.php';
(new Autoloader($rootPath . '/app'))->register();

$algorithmName = 'HS256';
$kid = null;

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--kid=')) {
        $kid = substr($argument, 6);
    } elseif (in_array($argument, ['-h', '--help'], true)) {
        echo "Uso: php scripts/jwt_generate_key.php [HS256|EdDSA] [--kid=identificador]\n";
        exit(0);
    } else {
        $algorithmName = $argument;
    }
}

$algorithm = Algorithm::tryFrom($algorithmName);

if ($algorithm === null) {
    fwrite(STDERR, "Algoritmo nao suportado: use HS256 ou EdDSA.\n");
    exit(1);
}

try {
    $key = KeyGenerator::generate($algorithm, $kid);
} catch (JwtConfigurationException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

echo "# Chave nova (kid {$key['kid']}). Guarde como segredo: quem a tem emite tokens validos.\n";
echo "JWT_ALGORITHM={$algorithm->value}\n";
echo "JWT_ACTIVE_KID={$key['kid']}\n";
echo "JWT_KEYS={$key['entry']}\n";
echo "#\n";
echo "# Rotacao (ADR 0001): mantenha a chave antiga em JWT_KEYS, separada por virgula\n";
echo "# (JWT_KEYS=<nova>,<antiga>), troque JWT_ACTIVE_KID, espere o JWT_ACCESS_TTL\n";
echo "# e so entao remova a antiga.\n";

if ($key['public_entry'] !== null) {
    echo "#\n";
    echo "# So a chave publica, para um servico que apenas verifica tokens:\n";
    echo "# {$key['public_entry']}\n";
}
