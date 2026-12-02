# API REST

Tudo que fica sob `/api` é API. Toda rota de API:
- responde **sempre em JSON**, inclusive os erros;
- **não usa sessão** nem o CSRF do painel; o único cookie é o refresh token do cliente web, só em `/api/v1/auth` (veja [Autenticação](#autenticacao));
- segue os verbos e os status codes do REST.

As rotas que exigem login usam **JWT Bearer**. As regras de segurança são imutáveis e estão em [`docs/adr/0001-autenticacao-jwt.md`](adr/0001-autenticacao-jwt.md).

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
| Login com e-mail ou senha errados | 401 | `invalid_credentials` |
| Refresh token inválido, vencido ou revogado | 401 | `invalid_refresh` |
| Autenticado, sem permissão (ou sem o escopo) | 403 | `forbidden` |
| Recurso ou rota inexistente | 404 | `not_found` |
| Método não suportado pela rota | 405 + `Allow` | `method_not_allowed` |
| Conflito de estado (o Service recusou) | 409 | o código do Service |
| `Content-Type` não suportado | 415 | `unsupported_media_type` |
| Validação (`FormRequest`) | 422 + `fields` | `validation_failed` |
| Limite de requisições | 429 + `Retry-After` | `too_many_requests` |
| Erro inesperado | 500 | `server_error` |

## Autenticação

Resumo do uso. Os porquês e as regras que não podem mudar estão no [ADR 0001](adr/0001-autenticacao-jwt.md).

| Rota | Autenticação | O que faz |
|---|---|---|
| `POST /api/v1/auth/login` | pública | `{email, password, client?}` → access token (10 min) + refresh token (14 dias) |
| `POST /api/v1/auth/refresh` | pública | troca o refresh token por um par novo; o refresh token usado deixa de valer |
| `POST /api/v1/auth/logout` | Bearer | encerra este access token na hora e revoga a família do refresh token enviado |
| `POST /api/v1/auth/logout-all` | Bearer | derruba todas as sessões da API do usuário (todos os dispositivos) |

- **Rotas protegidas** ficam no grupo do `App\Core\Middleware\Api\Authenticate` em `routes.php`. Dentro delas, `Authenticate::user()` devolve `uuid`, `name` e `email` (nunca o `id`), e `Authenticate::claims()` devolve as claims do token. A sessão do painel **não vale** na API.
- **Toda falha de token** responde o mesmo 401 (`unauthenticated`), sem dizer o motivo: sem header, malformado, assinatura, expirado, revogado, senha trocada ou usuário excluído. O motivo vai só para o log (`api_token_rejected`), sem o token.
- **Escopos (opcional):** `[Authenticate::scopes('users:write')]` na rota. Sem o escopo, a resposta é 403 com `WWW-Authenticate: Bearer error="insufficient_scope"`. Por padrão, o login não emite escopos.
- **Cliente nativo/mobile** (`client` ausente ou `"native"`): o refresh token vem no corpo e volta no corpo do `refresh` (`{"refresh_token": "..."}`).
- **Cliente web** (`"client": "web"`): o refresh token vai **só** no cookie `refresh_token` (`HttpOnly; Secure; SameSite=Strict; Path=/api/v1/auth`). Todo uso do cookie (`refresh`, `logout`) exige o cabeçalho `Origin` igual ao de `APP_URL` **e** `X-Requested-With: fetch`; sem os dois, a resposta é 403. Guarde o access token **em memória**, nunca em `localStorage`.
- **Senha trocada** (admin, perfil ou recuperação) ou **logout-all**: todos os access e refresh tokens anteriores param de valer na hora (`users.token_version`).
- **Limites:** login com 5 tentativas a cada 15 min por IP + e-mail e 30 a cada 15 min por IP; refresh com 30 a cada 15 min por IP. Ao estourar, 429 com `Retry-After`.
- **Configuração** (`.env`): `JWT_ALGORITHM`, `JWT_ACTIVE_KID`, `JWT_KEYS`, `JWT_ISSUER`, `JWT_AUDIENCE`, `JWT_ACCESS_TTL`, `JWT_REFRESH_TTL` e `JWT_LEEWAY`. Gere a chave com `php scripts/jwt_generate_key.php`. Sem configuração válida, as rotas protegidas respondem 500 e o log registra `critical`; o painel continua funcionando.
- **Hospedagem com Apache em CGI/FastCGI:** os dois `.htaccess` repassam o cabeçalho `Authorization` para o PHP. Sem isso, todo token chegaria vazio.

```bash
# Login (cliente nativo)
curl -s -X POST http://localhost:8002/api/v1/auth/login -H 'Content-Type: application/json' \
     -d '{"email":"ana@exemplo.com","password":"..."}'
# {"data":{"token_type":"Bearer","access_token":"eyJ...","expires_in":600,"refresh_token":"...","refresh_expires_in":1209600}}

curl -s http://localhost:8002/api/v1/users -H 'Authorization: Bearer eyJ...'

# Renovar: o refresh token antigo deixa de valer (usar de novo derruba a sessão inteira)
curl -s -X POST http://localhost:8002/api/v1/auth/refresh -H 'Content-Type: application/json' -d '{"refresh_token":"..."}'

# Cliente web (fetch): credentials para o cookie, e os dois cabeçalhos anti-CSRF
# fetch('/api/v1/auth/refresh', {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'fetch'}})
```

CORS não está habilitado: a API atende o próprio domínio e clientes nativos. Liberar outras origens é uma decisão de cada projeto e pede um ADR.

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
