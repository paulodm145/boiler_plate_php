# Cliente HTTP (fase 0) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Toda requisição HTTP de saída usa uma ferramenta só (`Http::` sobre `App\Http\Client`), sem `curl` nativo fora do transporte.

**Architecture:** A base de baixo nível já existe (`HttpRequest` → `HttpClient` com nova tentativa → `Transport`: `CurlTransport`/`FakeTransport`). Entra por cima uma fachada `Http` com construtor fluente imutável (`PendingRequest`) que monta o `HttpRequest` e manda pelo `HttpClient`. O transporte passa a ser um por processo (`Http::transport()`), então `Http::fake()` intercepta também S3 e Google Drive. Um teste da suíte proíbe `curl_*` e afins fora do `CurlTransport` (ADR 0003).

**Tech Stack:** PHP 8.2, extensão `curl`, runner próprio `scripts/test_install.php`.

**Spec:** `docs/superpowers/specs/2026-12-03-datagrid-e-formularios-design.md`, seção 10.

## Global Constraints

- PHP 8.2; sem Composer; sem acento em identificadores; nomes em inglês.
- `.env` só em `config/` (`config/http.php` lê `HTTP_*`; o resto usa `config('http.x')`).
- TLS sempre verificado, sem opção de desligar; sem seguir redirect; só `http`/`https`.
- Log e mensagens de erro sem query string, cabeçalhos ou corpo (`HttpRequest::describe()`).
- Commits semânticos no infinitivo em português (`feat(http): adicionar ...`).

## Review Focus

- URL relativa com `baseUrl` com/sem barra: `baseUrl('https://a.test/v1/')->get('/x')` → `https://a.test/v1/x` (teste na Task 3).
- `get($url, $query)` com URL que já tem `?`: junta com `&` (teste na Task 3).
- `post($url)` sem dados: sem corpo e sem `Content-Type` de JSON (teste na Task 3).
- `json()` sem chave continua devolvendo array (`[]` se inválido), porque o Google Drive depende disso (teste na Task 3).
- `HttpClient` criado **antes** de `Http::fake()` ainda é interceptado (transporte resolvido no envio; teste na Task 2).

---

### Task 1: ADR 0003, regra na suíte e configuração

**Files:**
- Create: `docs/adr/0003-requisicoes-http-de-saida.md`, `config/http.php`, `scripts/tests/http_usage_test.php`
- Modify: `docs/adr/README.md` (linha 0003), `.env.example` (bloco `HTTP_*`), `docker/php/php.ini` (`allow_url_fopen = Off`), `scripts/test_install.php` (require do teste novo, logo após `env_usage_test.php`)

**Interfaces:**
- Produces: `config('http.timeout')` int (padrão 60), `config('http.connect_timeout')` int (10), `config('http.attempts')` int (3, mínimo 1), `config('http.user_agent')` string (`HTTP_USER_AGENT` ou `APP_NAME`, ou `App`).

- [ ] **Step 1:** ADR 0003 (status aceito, 2026-12-04) com as regras imutáveis: (1) toda requisição HTTP de saída passa por `App\Http\Client`; `curl_*`, `fsockopen`, `stream_socket_client` e `file_get_contents`/`fopen`/`file`/`readfile`/`copy` com URL `http(s)` literal só no `CurlTransport`; (2) TLS verificado sempre; (3) timeout sempre; (4) sem seguir redirect; (5) log sem query/cabeçalhos/corpo; (6) testes não vão à rede: `Http::fake()` ou `FakeTransport`. Fora do escopo: SMTP (PHPMailer em `lib/`) e Redis (extensão).
- [ ] **Step 2:** Teste `scripts/tests/http_usage_test.php`, no formato do `env_usage_test.php`: varre `app/`, `config/`, `public/`, `routes.php`, `schedule.php`, `app/bindings.php`, `app/menu.php` e `scripts/*.php` (só o primeiro nível) com o regex `/\bcurl_[a-z_]+\s*\(|\bfsockopen\s*\(|\bstream_socket_client\s*\(|\b(?:file_get_contents|fopen|file|readfile|copy)\s*\(\s*['"]https?:\/\//i`; permitidos `app/Http/Client/CurlTransport.php` e `scripts/test_install.php` (infra de teste). `assertSame([], $offenders, 'use Http:: (App\Http\Client); veja docs/adr/0003')`.
- [ ] **Step 3:** Rodar `docker compose exec app php scripts/test_install.php`. Esperado: o teste novo passa (o código atual já cumpre) e nada mais quebra.
- [ ] **Step 4:** `config/http.php`, `.env.example`, `php.ini`, README dos ADRs. Commit: `docs(http): registrar o ADR 0003 das requisicoes HTTP de saida`.

### Task 2: transporte único, timeout por requisição e fake com mapa de URLs

**Files:**
- Create: `app/Http/Client/Http.php`
- Modify: `app/Http/Client/HttpRequest.php`, `CurlTransport.php`, `HttpClient.php`, `FakeTransport.php`
- Test: `scripts/tests/http_client_test.php` (novos `it()` no fim)

**Interfaces:**
- Produces:
  - `HttpRequest::__construct(..., ?bool $retryable = null, public ?int $timeout = null, public ?int $connectTimeout = null)` (parâmetros novos **no fim**, quem chama por posição não muda).
  - `CurlTransport::__construct(int $timeoutSeconds = 60, int $connectTimeoutSeconds = 10, string $userAgent = '')`: timeout da requisição vence o do construtor; `User-Agent` enviado se a requisição não trouxer um.
  - `HttpClient::__construct(?Transport $transport = null, int $attempts = 3, ...)`: transporte resolvido **no envio** (`$this->transport ?? Http::transport()`).
  - `Http::transport(): Transport` (fake ativo, ou um `CurlTransport` com `config('http.*')` guardado no processo), `Http::fake(array|callable $responses = []): FakeTransport`, `Http::reset(): void`, `Http::response(array|string $body = '', int $status = 200, array $headers = []): HttpResponse` (array vira JSON com `content-type: application/json`).
  - `FakeTransport`: array com chaves string = mapa `padrão => resposta`; `*` casa qualquer trecho; o padrão é comparado com a URL inteira e com ela sem o esquema; a resposta do mapa é `HttpResponse`, `Throwable` ou `callable(HttpRequest): HttpResponse`. Métodos `assertSent(callable(HttpRequest): bool): void`, `assertSentCount(int): void`, `assertNothingSent(): void` (lançam `RuntimeException` com a descrição).

- [ ] **Step 1: testes que falham**
  - `it('Http::fake intercepta um HttpClient criado antes do fake')`: `$client = new HttpClient(null, 1)`; `$fake = Http::fake([Http::response('ok')])`; `$client->send(new HttpRequest('GET', 'https://a.test/x'))->body === 'ok'`; `Http::reset()` no `finally`.
  - `it('fake com mapa escolhe a resposta pelo padrao da URL')`: `Http::fake(['viacep.com.br/ws/*' => Http::response(['cep' => '29100-000']), 'https://brasilapi.com.br/*' => Http::response([], 404)])`; GET em `https://viacep.com.br/ws/29100000/json/` → `json()['cep'] === '29100-000'`; GET em `https://brasilapi.com.br/api/cep/v2/1` → status 404; GET em `https://outro.test/` lança `RuntimeException`.
  - `it('assertSent, assertSentCount e assertNothingSent')`: depois de um envio, `assertSent(fn ($r) => $r->method === 'GET')` passa; `assertSentCount(2)` lança; `assertNothingSent()` lança; em fake novo `assertNothingSent()` passa.
  - `it('CurlTransport: timeout da requisicao e User-Agent')` (só com `curlTestServerAvailable()`): rota nova `/agent` no `fixtures/http_server.php` devolve `$_SERVER['HTTP_USER_AGENT']`; `new CurlTransport(60, 10, 'Teste/1.0')` → corpo `Teste/1.0`; requisição com `User-Agent` próprio vence. Rota `/slow` (`sleep(2)`) com `timeout: 1` lança `HttpException`.
- [ ] **Step 2:** Rodar a suíte. Esperado: os quatro falham (classe `Http` inexistente / parâmetros desconhecidos).
- [ ] **Step 3:** Implementar as assinaturas acima. `CURLOPT_TIMEOUT`/`CURLOPT_CONNECTTIMEOUT` = `$request->timeout ?? $this->timeoutSeconds`.
- [ ] **Step 4:** Rodar a suíte (MySQL). Esperado: tudo verde, inclusive `s3_test` e `google_drive_test`.
- [ ] **Step 5:** Commit `feat(http): usar um transporte por processo com fake por padrao de URL`.

### Task 3: `Http::` fluente e resposta mais rica

**Files:**
- Create: `app/Http/Client/PendingRequest.php`, `app/Http/Client/HttpResponseException.php`
- Modify: `app/Http/Client/Http.php` (`__callStatic` → `new PendingRequest()`, com `@method` no docblock), `app/Http/Client/HttpResponse.php`
- Test: `scripts/tests/http_facade_test.php` (require logo após `http_client_test.php`)

**Interfaces:**
- Produces `PendingRequest` (`final`, imutável: cada `with*` devolve um clone):
  - `baseUrl(string)`, `withHeaders(array<string,string>)`, `withToken(string $token, string $type = 'Bearer')`, `withBasicAuth(string $user, string $password)`, `accept(string)`, `acceptJson()`, `asJson()`, `asForm()`, `withBody(string $content, string $contentType)`, `timeout(int $seconds)`, `connectTimeout(int $seconds)`, `retry(int $attempts)` (mínimo 1).
  - `get(string $url, array $query = [])`, `head(string $url, array $query = [])`, `delete(string $url, array $data = [])`, `post|put|patch(string $url, array $data = [])`, `send(string $method, string $url, array $data = [], array $query = []): HttpResponse`.
  - Corpo: `$data` não vazio vira JSON (padrão, `Content-Type: application/json`) ou formulário com `asForm()` (`application/x-www-form-urlencoded`); `withBody()` vence `$data`; sem dados, sem corpo. Query com `http_build_query(..., PHP_QUERY_RFC3986)`, juntada com `&` se a URL já tiver `?`. URL relativa (sem `http(s)://`) só com `baseUrl`, juntando com uma barra só. Tentativas: `config('http.attempts')`, ou `retry()`.
- Produces em `HttpResponse`: `json(?string $key = null, mixed $default = null): mixed` (sem chave: array, `[]` se inválido; com chave: `Arr::get` com ponto), `failed(): bool` (>= 400), `clientError(): bool`, `serverError(): bool`, `throw(): static` (lança `HttpResponseException` em >= 400, com `public readonly HttpResponse $response` e mensagem `Resposta HTTP <status>.`).

- [ ] **Step 1: testes que falham** (todos com `$fake = Http::fake(fn (HttpRequest $r) => Http::response('ok'))` e `Http::reset()` no `finally`; as asserções olham `$fake->requests[0]`):
  - `get` com query: `Http::get('https://a.test/busca?x=1', ['q' => 'são paulo'])` → url `https://a.test/busca?x=1&q=s%C3%A3o%20paulo`, método `GET`, `body === null`.
  - `baseUrl` + `withToken` + `post` JSON: `Http::baseUrl('https://a.test/v1/')->withToken('t')->post('/pedidos', ['total' => 10])` → url `https://a.test/v1/pedidos`, header `Authorization: Bearer t`, `Content-Type: application/json`, body `{"total":10}`, `retryable === false`.
  - `asForm`: body `a=1&b=x%20y`, `Content-Type: application/x-www-form-urlencoded`.
  - `post` sem dados: `body === null` e sem `Content-Type`.
  - `withBasicAuth('u', 'p')` → `Authorization: Basic dTpw`; `acceptJson()` → `Accept: application/json`; `timeout(3)` → `$request->timeout === 3`.
  - Imutabilidade: `$base = Http::withHeaders(['X-A' => '1']); $base->withHeaders(['X-B' => '2']); $base->get('https://a.test/')` → sem `X-B`.
  - URL relativa sem `baseUrl` lança `InvalidArgumentException`.
  - `retry(2)` com fila `[Http::response('', 503), Http::response('ok')]` em GET → `body === 'ok'` (usar `Http::fake([...])` em lista; o `HttpClient` da `PendingRequest` dorme: aceitar `sleep` injetável via `PendingRequest::withoutSleeping()` **só se** a espera deixar o teste lento; o atraso base é 200 ms, aceitável).
  - Resposta: `Http::response(['data' => [['name' => 'Ana']]])->json('data.0.name') === 'Ana'`; `json('x', 'd') === 'd'`; `(new HttpResponse(200, [], 'lixo'))->json() === []`; 404 → `failed()` e `clientError()`; 503 → `serverError()`; `throw()` em 404 lança `HttpResponseException` cujo `$response->status === 404`; em 200 devolve a própria resposta.
- [ ] **Step 2:** Rodar. Esperado: falham (classes inexistentes).
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Rodar a suíte. Esperado: verde.
- [ ] **Step 5:** Commit `feat(http): adicionar a fachada Http com requisicao fluente`.

### Task 4: documentação

**Files:**
- Create: `docs/http.md` (guia: uso, fake nos testes, configuração, regras do ADR 0003, quando usar o `HttpClient` de baixo nível: corpo em arquivo e download para stream, como S3/Drive)
- Modify: `CLAUDE.md` (seção curta "Outgoing HTTP" apontando para `docs/http.md` e ADR 0003; trocar a frase do HttpClient na seção Files; linha `http.php` na lista de config), memória do roteiro.

- [ ] **Step 1:** Escrever; `php -l` em todos os arquivos PHP novos/alterados (`docker run --rm -v "$(pwd):/app" -w /app php:8.2-cli php -l <arquivo>`).
- [ ] **Step 2:** Suíte em MySQL e com `--user www-data`. Esperado: verde.
- [ ] **Step 3:** Commit `docs(http): documentar o cliente HTTP`; push, PR, merge (fluxo do repositório).
