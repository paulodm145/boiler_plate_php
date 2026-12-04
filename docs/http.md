# Cliente HTTP de saída

Toda requisição que a aplicação faz a outro servidor (API de terceiros, consulta de CEP, webhook, S3, Google Drive) passa por `App\Http\Client`. Regras em [`docs/adr/0003-requisicoes-http-de-saida.md`](adr/0003-requisicoes-http-de-saida.md): fora do `CurlTransport`, nada de `curl_*`, `fsockopen`, `stream_socket_client` ou `file_get_contents('https://...')`. A suíte falha se aparecerem (`scripts/tests/http_usage_test.php`).

## Uso

```php
use App\Http\Client\Http;

$response = Http::get('https://viacep.com.br/ws/29100000/json/');
$response = Http::timeout(3)->acceptJson()->get('https://api.exemplo.com/busca', ['q' => 'são paulo']);

$api = Http::baseUrl('https://api.exemplo.com/v1')->withToken($token)->acceptJson();   // base reaproveitável
$pedido = $api->post('/pedidos', ['total' => 1000])->throw()->json('data');           // corpo JSON
$api->delete('/pedidos/' . $uuid);

Http::asForm()->post('https://oauth.exemplo.com/token', ['grant_type' => 'refresh_token', 'refresh_token' => $t]);
Http::withBody($xml, 'application/xml')->put($url);
Http::withBasicAuth($user, $password)->retry(1)->get($url);
```

| Método | Para quê |
|---|---|
| `baseUrl($url)` | URL relativa (`/pedidos`) passa a ser aceita; sem `baseUrl`, URL relativa lança `InvalidArgumentException` |
| `withHeaders([...])`, `withToken($t, 'Bearer')`, `withBasicAuth($u, $p)`, `accept($type)`, `acceptJson()` | cabeçalhos |
| `asJson()` (padrão), `asForm()`, `withBody($texto, $contentType)` | formato do corpo; sem dados, sem corpo |
| `timeout($s)`, `connectTimeout($s)` | vencem `HTTP_TIMEOUT`/`HTTP_CONNECT_TIMEOUT` nesta requisição |
| `retry($n)` | total de tentativas (1 = sem nova tentativa) |
| `get($url, $query)`, `head`, `post($url, $data)`, `put`, `patch`, `delete`, `send($metodo, $url, $data, $query)` | envio |

Cada `with*` devolve uma **cópia**: uma base configurada pode ser reaproveitada sem vazar cabeçalhos entre chamadas.

### Resposta

```php
$response->status;              // int
$response->body;                // string
$response->header('ETag');      // nome sem diferença de maiúsculas
$response->json();              // array ([] se vazio ou inválido)
$response->json('data.0.name', 'padrão');
$response->successful();        // 2xx
$response->failed();            // >= 400 (clientError(), serverError())
$response->throw();             // HttpResponseException em 4xx/5xx; senão devolve a própria resposta
```

Um 4xx/5xx **não** lança sozinho: quem chama olha o status ou usa `throw()`. Falha de rede (sem resposta) lança `HttpException`.

### Novas tentativas

O `HttpClient` repete 429, 5xx e erro de rede com espera exponencial e jitter (respeita `Retry-After`, teto de 30 s), **só** em método idempotente (`GET`, `HEAD`, `PUT`, `DELETE`, `OPTIONS`). `POST` e `PATCH` nunca repetem sozinhos: a operação pode ter sido feita do outro lado.

## O que vale sempre (ADR 0003)

- TLS verificado, sem opção para desligar.
- Timeout sempre (`config/http.php`).
- Redirect não é seguido: um 3xx volta para quem chamou.
- Só `http` e `https`.
- Log e mensagens de erro com método e URL **sem query string**, nunca cabeçalhos ou corpo. Mesmo assim, não ponha segredo no caminho da URL.
- URL que vem do usuário (webhook configurável, por exemplo) pode apontar para a rede interna (SSRF): valide o destino antes de chamar.

## Configuração

`.env` → `config/http.php`:

| Variável | Padrão | |
|---|---|---|
| `HTTP_TIMEOUT` | `60` | segundos para a requisição inteira |
| `HTTP_CONNECT_TIMEOUT` | `10` | segundos para conectar |
| `HTTP_ATTEMPTS` | `3` | tentativas de `Http::` |
| `HTTP_USER_AGENT` | `APP_NAME` | enviado quando a requisição não traz um |

O PHP do Docker roda com `allow_url_fopen = Off`, reforço da regra; recomendado também em produção.

## Testes

Teste não vai à rede. `Http::fake()` troca o transporte do processo, então intercepta também S3, Google Drive e qualquer `HttpClient` já criado. Sempre `Http::reset()` num `finally`:

```php
try {
    $fake = Http::fake([
        'viacep.com.br/ws/*' => Http::response(['cep' => '29100-000', 'uf' => 'ES']),   // mapa: padrão de URL => resposta
        'brasilapi.com.br/*' => Http::response('', 503),
    ]);

    $result = (new CepService())->find('29100000');

    $fake->assertSent(fn (HttpRequest $r) => str_contains($r->url, '29100000'));
    $fake->assertSentCount(1);
} finally {
    Http::reset();
}
```

- Lista (`Http::fake([$r1, $r2])`): respostas em ordem. Callable (`Http::fake(fn (HttpRequest $r) => ...)`): uma função para todas. Mapa: `*` casa qualquer trecho, comparado com a URL inteira e com ela sem o esquema. A resposta pode ser `HttpResponse`, uma exceção (`new HttpException('timeout')`, simula rede fora) ou um callable.
- Requisição sem resposta no fake lança `RuntimeException`: nenhuma chamada escapa para a rede.
- `$fake->requests` tem as `HttpRequest` enviadas; `assertSent()`, `assertSentCount()`, `assertNothingSent()`.

## Baixo nível: `HttpClient` + `HttpRequest`

Para corpo vindo de arquivo (sem carregar na memória) e download direto para um stream, use o cliente de baixo nível, como fazem `S3Client` e `GoogleDriveDisk`:

```php
$http = new HttpClient();   // transporte do processo; nos testes, new HttpClient(new FakeTransport([...]), 1)
$response = $http->send(new HttpRequest('PUT', $url, ['Content-Type' => 'application/pdf'], bodyFile: $localPath));
$response = $http->send(new HttpRequest('GET', $url, sink: $stream));   // 2xx vai para $stream; erro fica em $response->body
```
