<?php

declare(strict_types=1);

use App\Http\Redirect;

echo "\nRedirect\n";

it('pedido AJAX recebe o destino em JSON (o fetch nao consome o Flash seguindo o 303)', function (): void {
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';

    try {
        ob_start();
        Redirect::to('/admin/users');
        $body = json_decode((string) ob_get_clean(), true);
    } finally {
        unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    }

    assertSame(['redirect' => '/admin/users'], $body);
});

it('pedido comum recebe 303 sem corpo', function (): void {
    ob_start();
    Redirect::to('/admin/users');
    $body = (string) ob_get_clean();

    assertSame('', $body);
    assertSame(303, http_response_code());
});
