# Fase 5: API REST, com rotas, versionamento e respostas padronizadas (design)

Data: 2026-11-29. Roteiro: `2026-11-27-atualizacao-do-boilerplate-roteiro.md`. Branch: `feature/fase-5-api`.

## Intenção

Deixar pronta a **estrutura** de uma API REST, para que o projeto derivado só escreva os endpoints:

- rotas sob `/api`, com versão opcional (`/api/v1/...`);
- todos os métodos HTTP;
- um formato único de resposta, de sucesso e de erro;
- os status codes certos em cada situação.

A **autenticação da API (JWT) não entra.** O dono vai fazê-la numa leva separada. Esta fase deixa só o ponto de encaixe, e ele **nega por padrão**.

## Decisões já tomadas (dono, 2026-11-29)

- Rotas padronizadas com o prefixo `/api` e versionamento **opcional**.
- Respostas em formato padronizado.
- Suporte a todos os métodos HTTP, seguindo REST.
- Status code correto em cada resposta.
- JWT e qualquer forma de autenticação ficam para depois, fora deste roteiro.

## Objetivos

1. **`Router` com todos os métodos:**
   - `get`, `post`, `put`, `patch`, `delete` e `options`, mais `match(array $methods, ...)` e `any(...)`;
   - `HEAD` continua respondendo pelo `GET`;
   - **405 Method Not Allowed com cabeçalho `Allow`** quando o caminho existe com outro método. Hoje isso dá 404;
   - **`OPTIONS` automático:** 204 com `Allow`, quando a rota não define um `OPTIONS` próprio.
2. **Grupos de rotas com prefixo e middleware:** `$router->group('/api/v1', function (Router $r) { ... }, [middlewares])`. Assim versionar é só abrir outro grupo (`/api/v2`), e uma API sem versão usa `/api` direto.
3. **Método por formulário (`_method`):** um `<form method="post">` com `_method=PUT|PATCH|DELETE` é roteado como esse método. Só vale em POST e só para esses três. Serve para as telas web seguirem REST também. A API usa o verbo real.
4. **Requisição da API** (`App\Http\Api\ApiRequest`):
   - o corpo JSON é lido uma vez;
   - JSON malformado dá **400** `invalid_json`;
   - em `POST`/`PUT`/`PATCH` com corpo, um `Content-Type` diferente de `application/json` dá **415** `unsupported_media_type`.
   
   O `FormRequest` (fase 3) já lê JSON. Na API, o `validate()` usa esse corpo.
5. **Resposta da API** (`App\Http\Api\ApiResponse`), num formato único:
   - sucesso com recurso: `{"data": {...}}`;
   - sucesso com lista paginada: `{"data": [...], "meta": {"total", "page", "per_page", "pages", "from", "to"}, "links": {"self", "first", "prev", "next", "last"}}`, montado a partir do `Page` e do `ListQuery` (fase 3);
   - erro: `{"error": {"code": "not_found", "message": "Recurso não encontrado.", "fields": {"email": ["..."]}}, "request_id": "a1b2c3d4"}`, em que `fields` só aparece em erro de validação;
   - os helpers: `ok($data, int $status = 200)`, `created($data, string $location)` (201 + `Location`), `noContent()` (204, sem corpo), `paginated(Page $page, ListQuery $list, callable $map = null)`, `error(string $code, int $status, string $message = '', array $fields = [])` e `fromResult(ServiceResult $r, array $statusByCode = [])`.
6. **Um formato de erro JSON só para o app inteiro.** O `ErrorPage` (404/403/500 em JSON), o `ValidationResponder` (422) e o `JsonResponse` passam a usar o formato de erro acima, e a rota `/api/*` sempre responde JSON, mesmo sem `Accept`. *(Decisão do Claude: hoje há três formatos de erro JSON diferentes; o `migrate-progress.js` só olha o status, então não quebra.)*
7. **API sem sessão e sem CSRF:**
   - requisições para `/api/*` não iniciam sessão nem mandam cookie;
   - não passam pelo `VerifyCsrfToken`;
   - não usam `Flash`.
   
   O estado vem só do token, quando a autenticação existir.
8. **Ponto de encaixe da autenticação:** o middleware `App\Core\Middleware\Api\Authenticate` hoje **sempre responde 401** `unauthenticated` (fail-closed), com um comentário dizendo onde entra o JWT. As rotas que exigem login já o declaram. Quando o JWT chegar, só esse middleware muda.
9. **Exemplo de referência:**
   - `GET /api/v1/status` é público e devolve `{"data": {"name", "version", "server_time"}}`, em UTC ISO 8601;
   - `/api/v1/users` é um CRUD completo (`GET` lista paginada, `GET /{uuid}`, `POST`, `PUT`, `PATCH`, `DELETE`), reaproveitando o `UserService` e os requests da fase 3, atrás do `Authenticate`. Até existir JWT, essas rotas respondem 401. Os testes usam um middleware de teste que deixa passar.
10. **Documentação:** a seção "API" no CLAUDE.md e `docs/api.md`, com as convenções, a tabela de status codes e o exemplo com `curl`. Sem OpenAPI por enquanto. *(Decisão do Claude: OpenAPI vale quando houver endpoints reais e autenticação.)*

## Status codes (tabela que vai para a documentação)

| Situação | Status | `error.code` |
|---|---|---|
| GET/PUT/PATCH com sucesso | 200 | — |
| POST que criou | 201 + `Location` | — |
| DELETE (ou ação sem corpo) com sucesso | 204, sem corpo | — |
| JSON malformado | 400 | `invalid_json` |
| Sem autenticação ou token inválido | 401 | `unauthenticated` |
| Autenticado, sem permissão | 403 | `forbidden` |
| Recurso ou rota inexistente | 404 | `not_found` |
| Método não suportado pela rota | 405 + `Allow` | `method_not_allowed` |
| Conflito de estado (ex.: e-mail já usado, se o Service devolver `email_taken`) | 409 | o código do Service |
| `Content-Type` não suportado | 415 | `unsupported_media_type` |
| Validação | 422 + `fields` | `validation_failed` |
| Limite de requisições | 429 + `Retry-After` | `too_many_requests` |
| Erro inesperado | 500 + `request_id` | `server_error` |

`fromResult()` mapeia `not_found` → 404, `forbidden` → 403 e o restante → 422. Cada endpoint pode passar `['email_taken' => 409]`.

## Não-objetivos

- Autenticação (JWT, token de API, OAuth) e emissão de tokens. Fica para a leva separada do dono.
- CORS. Vai junto com a autenticação, porque depende de quem consome a API.
- Limite de requisições por token. O `RateLimiter` existe, mas o limite por cliente depende da autenticação.
- OpenAPI/Swagger, coleção Postman e versionamento por cabeçalho (`Accept-Version`). A versão vai no caminho.

## Anti-objetivos

- Endpoint que exija login e fique **aberto** até o JWT chegar. O encaixe nega por padrão.
- Cookie de sessão emitido ou lido em `/api/*`, o que deixaria a API sujeita a CSRF.
- Um mesmo erro com formatos diferentes conforme quem o gerou.
- `id` interno na resposta. Usa-se sempre o `uuid`, como no resto do boilerplate.

## Peças e arquivos

- `app/Core/Router.php`:
  - os novos métodos de registro;
  - `group()`;
  - `match()`/`any()`;
  - o 405 com `Allow` e o `OPTIONS` automático no `resolve()` (resultado `method_not_allowed` com a lista de métodos);
  - o `_method` no `dispatch()`;
  - o `resolve()` continua sem efeitos colaterais.
- `app/Http/Api/ApiRequest.php`: `isApiPath(string $path): bool`, `json(): array` (400/415 via `ApiException`) e `query(string $key)`.
- `app/Http/Api/ApiResponse.php` e `app/Http/Api/ApiException.php` (status + code + message + fields). O `ApiException` é capturado no `Router::dispatch()`, como a `ValidationException`.
- `app/Core/ErrorPage.php`: `wantsJson()` passa a ser verdadeiro também para `/api/*`, e o JSON vira o formato único.
- `app/Http/ValidationResponder.php` e `app/Http/JsonResponse.php`: formato único.
- `public/index.php`: em `/api/*`, pula o `Auth::start()`/`flash_validation_state()` e mantém os cabeçalhos de segurança.
- `app/Core/Middleware/Api/Authenticate.php`: o encaixe, fail-closed.
- `app/Controllers/Api/V1/StatusController.php` e `app/Controllers/Api/V1/UserController.php`.
- `routes.php`: um grupo `/api/v1` no fim do arquivo, com a seção comentada.

## Testes (TDD)

- **`Router`:**
  - `put`/`patch`/`delete` resolvem;
  - `HEAD` cai no `GET`;
  - método errado num caminho existente → `method_not_allowed` com `Allow` em ordem estável;
  - caminho inexistente → `not_found`;
  - `OPTIONS` automático → 204 com `Allow` (incluindo `OPTIONS`/`HEAD`);
  - `group()` aplica o prefixo e os middlewares do grupo antes dos da rota;
  - grupos aninhados;
  - `_method=DELETE` em POST é roteado como DELETE;
  - `_method` em GET é ignorado;
  - `_method=GET` é ignorado.
- **`ApiRequest`:** JSON válido; corpo vazio dá `[]`; malformado dá 400; `POST` com `text/plain` dá 415; `GET` sem corpo não exige `Content-Type`.
- **`ApiResponse`:**
  - `ok` monta o envelope;
  - `created` com `Location`;
  - `noContent` sem corpo;
  - `paginated` com `meta` e `links` (`prev`/`next` nulos nas pontas);
  - `error` com e sem `fields`;
  - `fromResult` com mapa customizado (409).
- **Formato único de erro:** `ErrorPage` em `/api/x` sem `Accept` responde JSON 404 no formato novo; `ValidationResponder` 422 com `fields`.
- **`Authenticate`:** sempre 401 `unauthenticated`.
- **`UserController` da API** (com um middleware de teste no lugar do `Authenticate`):
  - lista paginada;
  - `GET` por uuid (200/404);
  - `POST` válido → 201 com `Location` e sem `id`/`password`;
  - `POST` inválido → 422 com `fields`;
  - e-mail repetido → 409;
  - `PUT`/`PATCH` → 200;
  - `DELETE` → 204;
  - `DELETE` de si mesmo → 422 `cannot_delete_self`.
- **Ponta a ponta com `curl`:**
  - `GET /api/v1/status` → 200 sem `Set-Cookie`;
  - `GET /api/v1/users` → 401 JSON;
  - `DELETE /api/v1/status` → 405 com `Allow: GET, HEAD, OPTIONS`;
  - `OPTIONS /api/v1/status` → 204;
  - `/api/v1/nada` → 404 JSON;
  - `POST` com JSON quebrado numa rota pública de teste → 400.
  
  Também confiro que as telas web seguem funcionando: login, usuários e o polling do `/admin/atualizar`.

## Decisões do Claude (confira ao ler)

- Um formato de erro JSON único para o app inteiro, e não só para a API.
- As rotas da API ficam no mesmo `routes.php`, num `group('/api/v1', ...)`, sem arquivo separado.
- O CRUD de exemplo fica atrás do encaixe de autenticação fechado. Responde 401 até o JWT existir, e os testes cobrem o comportamento por trás dele.
- O `_method` para formulários web entra agora, porque "todos os métodos HTTP seguindo REST" vale também para as telas. As rotas web atuais (`POST .../delete`) não mudam nesta fase.
- Conflito de regra de negócio (`email_taken`) responde 409 no exemplo da API. Na web ele continua virando erro no campo.
- Sem OpenAPI agora.
