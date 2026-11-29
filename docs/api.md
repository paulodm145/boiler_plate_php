# API REST

Tudo que fica sob `/api` é API. Toda rota de API:
- responde **sempre em JSON**, inclusive os erros;
- **não usa sessão nem cookie** e não passa por CSRF;
- segue os verbos e os status codes do REST.

A autenticação (JWT) ainda não existe: as rotas que exigem login respondem **401** até ela chegar (veja [Autenticação](#autenticacao)).

## Rotas de API

As rotas ficam no `routes.php`, no bloco **API REST** do fim do arquivo, dentro de um `group()`:

```php
$router->group('/api/v1', function (Router $api): void {
    // Pública
    $api->get('/status', [ApiStatusController::class, 'show']);

    // Exigem login: o grupo aplica o Api\Authenticate a todas
    $api->group('', function (Router $auth): void {
        $auth->get('/users', [ApiUserController::class, 'index']);
        $auth->post('/users', [ApiUserController::class, 'store']);
        $auth->get('/users/{userUuid}', [ApiUserController::class, 'show']);
        $auth->match(['PUT', 'PATCH'], '/users/{userUuid}', [ApiUserController::class, 'update']);
        $auth->delete('/users/{userUuid}', [ApiUserController::class, 'destroy']);
    }, [ApiAuthenticate::class]);
});
```

### Métodos

| Registro | Uso REST |
|---|---|
| `$router->get($path, $handler, $mw)` | ler (lista ou item) |
| `$router->post(...)` | criar |
| `$router->put(...)` | substituir o recurso |
| `$router->patch(...)` | alterar parte do recurso |
| `$router->delete(...)` | apagar |
| `$router->options(...)` | raro: o `OPTIONS` já é automático |
| `$router->match(['PUT', 'PATCH'], ...)` | a mesma ação para vários verbos |
| `$router->any(...)` | GET, POST, PUT, PATCH e DELETE |

O `Router` também cuida sozinho de três coisas:
- `HEAD` responde pela rota `GET`;
- um caminho que existe com **outro** método responde **405** com o cabeçalho `Allow`, por exemplo `Allow: GET, HEAD, OPTIONS`;
- `OPTIONS` sem rota própria responde **204** com o `Allow`.

### Grupos, prefixo e versão

- `group($prefix, $callback, $middlewares)` aplica o prefixo a todas as rotas de dentro. Os middlewares do grupo rodam **antes** dos da rota, e os grupos podem ser aninhados.
- **A versão é opcional e vai no caminho:**
  - sem versão: `group('/api', ...)` → `/api/clientes`;
  - com versão: `group('/api/v1', ...)` → `/api/v1/clientes`.
- **Para abrir uma v2 sem quebrar a v1,** crie outro grupo ao lado (`group('/api/v2', ...)`) com controllers em `App\Controllers\Api\V2`. A v1 continua como está até ser desligada. Não misture versões no mesmo controller.
- **Parâmetros de rota** são identificadores públicos (`{userUuid}`, `{slug}`), nunca o `id` interno.

### Controllers

Os controllers ficam em `app/Controllers/Api/V1/<Recurso>Controller.php` (namespace `App\Controllers\Api\V1`). `PUT` substitui o recurso, então manda todos os campos obrigatórios. `PATCH` altera só o que veio: o exemplo completa o corpo com o registro atual antes de validar. No exemplo de usuários, trocar a senha pede `password` + `password_confirmation`. Seguem as mesmas camadas da web: o `FormRequest` valida, o Service decide e o `ApiResponse` responde. Os nomes de ação convencionais são `index`, `show`, `store`, `update` e `destroy`. O exemplo de referência é `App\Controllers\Api\V1\UserController`.

```php
public function store(): void
{
    $data = (new StoreClientRequest())->validated(ApiRequest::json());   // 400/415/422 sozinhos
    $result = $this->clients->create($data);

    if (!$result->isOk()) {
        ApiResponse::fromResult($result, ['cnpj_taken' => 409]);
        return;
    }

    ApiResponse::created($result->data(), '/api/v1/clients/' . $result->data()['uuid']);
}
```

## Requisição

- O corpo é **JSON** (`Content-Type: application/json`), lido com `ApiRequest::json()`, e precisa ser um objeto:
  - corpo vazio → `[]`;
  - JSON malformado, um escalar (`"abc"`, `123`) ou uma lista → **400** `invalid_json`;
  - `POST`/`PUT`/`PATCH`/`DELETE` com corpo em outro `Content-Type` → **415** `unsupported_media_type`.
- **Listas** aceitam os parâmetros de listagem do boilerplate: `page`, `per_page` (`10|25|50|100`), `sort`, `dir` (`asc|desc`) e `q`.
- **Datas e horas** vão em UTC, ISO 8601 (`2026-11-29T13:04:50Z`).

## Resposta

| Caso | Corpo |
|---|---|
| recurso | `{"data": {...}}` |
| lista paginada | `{"data": [...], "meta": {"total", "page", "per_page", "pages", "from", "to"}, "links": {"self", "first", "prev", "next", "last"}}` (`prev`/`next` são `null` nas pontas) |
| sem conteúdo | nenhum corpo (204) |
| erro | `{"error": {"code": "not_found", "message": "Recurso não encontrado.", "fields": {...}}, "request_id": "a1b2c3d4"}` (`fields` só na validação) |

O formato de erro é **o mesmo em todo o app**: o `ErrorPage` em JSON, a validação (422), o `JsonResponse`, a API e também o detalhe de erro com `APP_DEBUG=true`, que numa rota `/api` sai como `server_error` com a mensagem da exceção. A única exceção é o assistente `/install`, que tem respostas próprias lidas pelo JavaScript dele. O `request_id` é o mesmo da linha do log (`storage/logs/app-AAAA-MM-DD.log`).

Helpers (`App\Http\Api\ApiResponse`):

| Helper | Status |
|---|---|
| `ok($data, $status = 200)` | 200 |
| `created($data, $location)` | 201 + `Location` |
| `noContent()` | 204 |
| `paginated(Page $page, ListQuery $list, ?callable $map)` | 200 |
| `error($code, $status, $message = '', $fields = [], $headers = [])` | o informado |
| `fromResult(ServiceResult $r, $statusByCode = [], $okStatus = 200)` | do mapa → `not_found` 404 / `forbidden` 403 / `unauthenticated` 401 → 422 |

Em qualquer ponto (controller, Service chamado por ele ou **middleware**, como a autenticação), para interromper com um erro: `throw new ApiException('code', 409, 'Mensagem.')`, que o `Router` transforma na resposta.

## Status codes

| Situação | Status | `error.code` |
|---|---|---|
| GET/PUT/PATCH com sucesso | 200 | — |
| POST que criou | 201 + `Location` | — |
| DELETE (ou ação sem corpo) com sucesso | 204 | — |
| JSON malformado | 400 | `invalid_json` |
| Sem autenticação ou token inválido | 401 + `WWW-Authenticate: Bearer` | `unauthenticated` |
| Autenticado, sem permissão | 403 | `forbidden` |
| Recurso ou rota inexistente | 404 | `not_found` |
| Método não suportado pela rota | 405 + `Allow` | `method_not_allowed` |
| Conflito de estado (o Service recusou) | 409 | o código do Service |
| `Content-Type` não suportado | 415 | `unsupported_media_type` |
| Validação (`FormRequest`) | 422 + `fields` | `validation_failed` |
| Limite de requisições | 429 + `Retry-After` | `too_many_requests` |
| Erro inesperado | 500 | `server_error` |

## Autenticação

`App\Core\Middleware\Api\Authenticate` é o **encaixe** da autenticação. Hoje ele **nega tudo** com 401, para que nenhuma rota que exige login fique aberta enquanto a autenticação não existe. A sessão do painel admin **não vale** na API.

Quando o JWT for implementado, só esse middleware muda: ele lê `Authorization: Bearer <token>`, valida, guarda o usuário (`Authenticate::user()`) e deixa a requisição seguir. A rota pública fica fora do grupo autenticado, e a rota protegida fica dentro.

CORS e limite de requisições por cliente vêm junto com a autenticação.

## Exemplos com curl

```bash
curl -s http://localhost:8002/api/v1/status
# {"data":{"name":"App Boilerplate","version":"1","server_time":"2026-11-29T13:04:50Z"}}

curl -s -i http://localhost:8002/api/v1/users
# HTTP/1.1 401 Unauthorized
# WWW-Authenticate: Bearer
# {"error":{"code":"unauthenticated","message":"Autenticação necessária."},"request_id":"a0909f23"}

curl -s -i -X DELETE http://localhost:8002/api/v1/status
# HTTP/1.1 405 Method Not Allowed
# Allow: GET, HEAD, OPTIONS

curl -s -i -X OPTIONS http://localhost:8002/api/v1/users/abc
# HTTP/1.1 204 No Content
# Allow: GET, HEAD, PUT, PATCH, DELETE, OPTIONS
```

## Formulários web (`_method`)

Fora da API, um `<form method="post">` pode pedir `PUT`, `PATCH` ou `DELETE` com um campo oculto. Só vale em POST e só para esses três:

```html
<form method="post" action="/admin/clients/<?= e($client['uuid']) ?>">
    <?= \App\Core\Csrf::field() ?>
    <input type="hidden" name="_method" value="DELETE">
    ...
</form>
```

A rota web é registrada com o verbo real (`$router->delete('/admin/clients/{clientUuid}', ..., [VerifyCsrfToken::class, RequireAuth::class])`). A API usa o verbo de verdade, sem `_method`.
