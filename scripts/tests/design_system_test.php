<?php

declare(strict_types=1);

use App\Core\Middleware\RequireDevelopment;
use App\Core\Router;
use App\Http\Requests\DesignSystemExampleRequest;
use App\Validation\ValidationException;

echo "\nDesign system\n";

class TestDesignSystemExampleRequest extends DesignSystemExampleRequest
{
    public static function summary(array $file): array
    {
        return static::fileSummary($file);
    }
}

function validExample(array $changes = []): array
{
    return array_merge([
        'name' => '  Ana Souza ',
        'email' => 'ana@exemplo.com',
        'cpf' => '529.982.247-25',
        'cnpj' => '12.abc.345/01de-35',
        'cep' => '29100-000',
        'phone' => '(27) 99999-1234',
        'born_on' => '24/11/1990',
        'credit' => '1.234,56',
        'weight' => '1.234,567',
        'quantity' => '1.234',
        'code' => 'AB-1234',
        'plan' => 'pro',
        'notes' => '',
        'accepted' => '1',
    ], $changes);
}

it('RequireDevelopment esconde a pagina em producao e libera fora dela', function (): void {
    // Env::get le primeiro o $_ENV (que o .env preencheu); o teste troca o valor ali.
    $original = $_ENV['APP_ENV'] ?? null;

    try {
        $_ENV['APP_ENV'] = 'production';
        ob_start();
        $outcome = (new RequireDevelopment())->handle([]);
        ob_end_clean();
        assertSame(Router::HALT, $outcome);
        assertSame(404, http_response_code());

        $_ENV['APP_ENV'] = 'local';
        assertSame(null, (new RequireDevelopment())->handle([]));
    } finally {
        if ($original === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $original;
        }
    }
});

it('formulario de exemplo valido sai convertido para o banco', function (): void {
    $data = DesignSystemExampleRequest::validate(validExample());

    assertSame('Ana Souza', $data['name']);
    assertSame('1990-11-24', $data['born_on']);
    assertSame(123456, $data['credit_cents']);
    assertFalse(array_key_exists('credit', $data));
    assertSame('1234.567', $data['weight']);
    assertSame(1234, $data['quantity']);
    assertSame('12.ABC.345/01DE-35', $data['cnpj']);
    assertSame(true, $data['accepted']);
    assertSame(null, $data['attachment']);
});

it('formulario de exemplo invalido aponta cada campo', function (): void {
    try {
        DesignSystemExampleRequest::validate(validExample([
            'cnpj' => '12.ABC.345/01DE-36',
            'born_on' => '31/02/2026',
            'accepted' => null,
            'plan' => 'gold',
        ]));
        throw new RuntimeException('devia ter lancado');
    } catch (ValidationException $exception) {
        foreach (['cnpj', 'born_on', 'accepted', 'plan'] as $field) {
            assertTrue($exception->errors()->has($field), $field);
        }
    }
});

it('resumo do arquivo nao traz o caminho temporario', function (): void {
    $path = tempDir() . '/upload.png';
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

    $summary = TestDesignSystemExampleRequest::summary(['name' => '../foto.png', 'tmp_name' => $path, 'error' => 0, 'size' => 1]);

    assertSame(['name' => 'foto.png', 'type' => 'image/png', 'size' => filesize($path)], $summary);
});

it('arquivo forjado com error NO_FILE nao vira resumo de um arquivo do servidor', function (): void {
    $data = DesignSystemExampleRequest::validate(validExample([
        'attachment' => ['name' => 'x', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
    ]));

    assertSame(null, $data['attachment']);
});

it('quantidade so tira o ponto do milhar: 1.234 vale 1234, 1.5 e recusado', function (): void {
    assertSame(1234, DesignSystemExampleRequest::validate(validExample(['quantity' => '1.234']))['quantity']);

    try {
        DesignSystemExampleRequest::validate(validExample(['quantity' => '1.5']));
        throw new RuntimeException('devia ter lancado');
    } catch (ValidationException $exception) {
        assertTrue($exception->errors()->has('quantity'));
    }
});

it('producao reconhecida mesmo com maiuscula e espaco no .env', function (): void {
    $original = $_ENV['APP_ENV'] ?? null;

    try {
        foreach (['Production', ' production ', 'PRODUCTION'] as $value) {
            $_ENV['APP_ENV'] = $value;
            assertTrue(RequireDevelopment::isProduction(), $value);
        }

        $_ENV['APP_ENV'] = 'local';
        assertFalse(RequireDevelopment::isProduction());
    } finally {
        if ($original === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $original;
        }
    }
});
