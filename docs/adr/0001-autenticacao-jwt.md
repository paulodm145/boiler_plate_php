# ADR 0001 — Autenticação da API com JWT

- **Status:** aceito (2026-12-02)
- **Data:** 2026-12-02
- **Escopo:** somente `/api/*`. O painel (`/admin`) continua com sessão + CSRF.

## Contexto

A API (`/api/v1`, ver `docs/api.md`) já existe sem sessão e sem cookie. As rotas que exigem login ficam no grupo protegido por `App\Core\Middleware\Api\Authenticate`, que hoje **nega tudo com 401**. Este ADR define como esse middleware passa a aceitar um access token JWT e como os tokens são emitidos, renovados e revogados.

Restrições que valem para tudo abaixo (CLAUDE.md):

- Hospedagem compartilhada só com FTP: **sem Composer, sem biblioteca externa**. Só extensões nativas (`hash`, `sodium`, `json`).
- PHP 8.2 como alvo: nada de 8.3+ (`json_validate`, `#[\Override]`, constantes de classe tipadas).
- MySQL **e** PostgreSQL: todo SQL passa pelo dialeto (`$db->dialect()`).
- Camadas do projeto: Controller → FormRequest → Service (`ServiceResult`) → Repository. Infraestrutura sem regra de negócio fica em `App\Core`.
- Testes no runner próprio (`scripts/test_install.php`), sem PHPUnit. Checagem estática: `php -l` em PHP 8.2 (não há PHPStan; ver "Qualidade").
- Identificador público é o `uuid`; o `id` interno não sai da camada de dados.
- Erro da API no formato único: `{"error": {"code", "message"}, "request_id"}`.

Este é o primeiro ADR do boilerplate. As regras marcadas como **imutáveis** só mudam com um novo ADR que substitua este.

## Decisão

### Visão geral

| Peça | O que é |
|---|---|
| Access token | JWT (JWS compacto) de vida curta, padrão **10 min** (`JWT_ACCESS_TTL`), em `Authorization: Bearer <token>`. Header `typ: at+jwt`. |
| Refresh token | **Opaco, não é JWT.** `random_bytes(32)` em base64url. No banco vai só o **SHA-256**. Vida padrão **14 dias** (`JWT_REFRESH_TTL`). Rotação obrigatória a cada uso. |
| Algoritmos | **HS256** (padrão, `hash_hmac`) e **EdDSA/Ed25519** (`sodium_crypto_sign_detached` / `sodium_crypto_sign_verify_detached`). Nada de RS256/ES256, JWE, JWK remoto ou token aninhado. |
| Revogação | Logout: `jti` vai para uma denylist até o `exp`. Logout geral / troca de senha: `users.token_version` sobe e todos os refresh tokens do usuário são revogados. |

### Onde fica cada coisa (adaptação ao repo)

O pedido original usava `src/Shared`, `src/Auth/Actions`, `routes/api/` e comandos de console. Neste repo, sem mudar a intenção:

```
app/Core/Clock.php                         relógio injetável (testes sem sleep)
app/Core/AuthenticationException.php       base de toda falha de autenticação
app/Core/Jwt/                              infraestrutura pura, sem regra de negócio
    Algorithm.php                          enum: HS256, ED_DSA
    TokenType.php                          enum: ACCESS = 'at+jwt'
    JwtKey.php, KeySet.php, JwtConfig.php
    JwtEncoder.php, JwtDecoder.php, Claims.php, Base64Url.php
    Exception/                             InvalidTokenException e ExpiredTokenException (estendem a base
                                           acima); JwtConfigurationException estende RuntimeException,
                                           de propósito: config ruim vira 500, nunca 401
app/Services/Auth/ApiTokenService.php      emitir par, renovar (rotação), revogar, revogar todos
app/Services/Auth/TokenPair.php            DTO readonly da resposta
app/Repositories/RefreshTokenRepository.php
app/Repositories/RevokedAccessTokenRepository.php   a denylist (ver "Denylist")
app/Core/Middleware/Api/Authenticate.php   passa a validar o JWT (mesmo nome, já está em routes.php)
app/Controllers/Api/V1/AuthController.php  login, refresh, logout, logoutAll
app/Http/Requests/Api/LoginRequest.php
config/jwt.php                             lê o .env
scripts/jwt_generate_key.php               gera chave HS256 ou par Ed25519 no formato do .env
scripts/jwt_prune_tokens.php               apaga refresh tokens e entradas da denylist expirados
database/migrations/010_create_refresh_tokens_table.{mysql,pgsql}.sql
database/migrations/011_create_revoked_access_tokens_table.{mysql,pgsql}.sql
database/migrations/012_add_token_version_to_users.sql
```

As "Actions" pedidas viram métodos de **um** Service (`issue`, `refresh`, `revoke`, `revokeAll`), seguindo o padrão de `App\Services\Auth\PasswordResetService`. Os repositórios são classes concretas, sem interface.

Todo arquivo **novo** começa com `declare(strict_types=1);`. Arquivos existentes só ganham quando forem reescritos.

### Rotas

No bloco `API REST` de `routes.php`:

```php
$router->group('/api/v1', function (Router $api): void {
    $api->post('/auth/login', [AuthController::class, 'login']);
    $api->post('/auth/refresh', [AuthController::class, 'refresh']);

    $api->group('', function (Router $auth): void {
        $auth->post('/auth/logout', [AuthController::class, 'logout']);
        $auth->post('/auth/logout-all', [AuthController::class, 'logoutAll']);
        // ... rotas protegidas já existentes (/users)
    }, [ApiAuthenticate::class]);
});
```

Uma rota usa **sessão + CSRF ou JWT, nunca os dois**. Nenhuma rota de `/api/*` lê `$_SESSION` nem `Auth::user()`.

## Regras imutáveis de segurança

Cada regra tem pelo menos um teste que reproduz o ataque e comprova que ele falha (numeração usada nos testes: `A01`…`A21`).

### Decodificação e verificação (`JwtDecoder`)

A ordem é fixa, e nada do payload é lido antes de a assinatura ser verificada:

1. **A01 — Tamanho:** token com mais de **8 KB** é rejeitado antes de qualquer parsing.
2. **A02 — Segmentos:** exatamente 3, nenhum vazio.
3. **A03 — Base64url estrito:** `base64_decode($s, true)` sobre o alfabeto base64url, rejeitando `=`, `+`, `/`, espaço ou qualquer caractere fora de `[A-Za-z0-9_-]`, além de comprimento impossível (`len % 4 === 1`).
4. **A04 — JSON:** `json_decode(..., true, 8, JSON_THROW_ON_ERROR)` (profundidade máxima 8), e header e payload precisam ser objetos JSON (lista, escalar ou `null` → rejeita). **Risco aceito:** o PHP não detecta chave duplicada (a última vence). Mitigação: o header só aceita uma lista fechada de chaves, e a assinatura cobre os bytes originais, então só um emissor com a chave poderia produzir JSON ambíguo, e nós não produzimos.
5. **A05 — Lista fechada de headers:** só `alg`, `typ` e `kid`. Qualquer outro header, inclusive **`jku`, `x5u`, `jwk`, `x5c`, `crit`**, `enc` e `zip`, rejeita o token. Nunca buscamos chave remota.
6. **A06 — `typ`:** exige `at+jwt` (RFC 9068; aceita também `application/at+jwt`, sem diferenciar maiúsculas). Outro JWT que o sistema venha a emitir não vale como access token.
7. **A07 — Injeção via `kid`:** o `kid` é obrigatório, validado com `/^[A-Za-z0-9_-]{1,64}$/` e usado **apenas** como chave de um array em memória (`KeySet`). Nunca entra em caminho de arquivo, SQL, URL, log sem escape ou comando. Um `kid` desconhecido é rejeitado.
8. **A08 — `alg: none`:** rejeitado sempre, em qualquer grafia (`none`, `None`, `NONE`).
9. **A09 — Confusão de algoritmo:** quem define o algoritmo é a **chave** (`JwtKey->algorithm`), nunca o header. O `alg` do header só é comparado com o da chave e, se for diferente, rejeita. Teste: token HS256 assinado usando a chave **pública** Ed25519 como segredo HMAC.
10. **A10 — Assinatura:** verificada sobre os **bytes originais recebidos** `header.payload`, sem re-codificar. HMAC é comparado com **`hash_equals`** (nunca `===`/`strcmp`). Ed25519 confere antes o tamanho (64 bytes) e trata `SodiumException` como token inválido.
11. **A11 — Sem caminho sem verificação:** não existe `decodeUnverified()`, `peek()` nem nada parecido. `JwtDecoder::decode()` é o único método público e devolve `Claims` só depois de verificar.

```php
// Seleção da verificação: pela chave, com match sem default permissivo.
private function verify(JwtKey $key, string $signingInput, string $signature): bool
{
    return match ($key->algorithm) {
        Algorithm::HS256 => hash_equals(hash_hmac('sha256', $signingInput, $key->secret(), true), $signature),
        Algorithm::ED_DSA => strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $signingInput, $key->publicKey()),
    };
}
```

### Claims (`Claims`)

12. **A12 — Temporais:** `exp` e `iat` são obrigatórios, `nbf` é respeitado se presente, com **leeway padrão de 30 s** (`JWT_LEEWAY`). Os três têm de ser **inteiros não negativos**: string, float, bool ou negativo rejeitam. `iat` no futuro além do leeway rejeita. `exp` vencido lança `ExpiredTokenException` (só muda o nível do log; a resposta é a mesma).
13. **A13 — `iss` e `aud`:** obrigatórios e comparados com a config. `aud` pode ser string ou lista de strings, e a lista precisa conter a audiência configurada.
14. **A14 — `sub` e `jti`:** obrigatórios. `sub` é o **uuid** do usuário (nunca id interno, e-mail ou CPF). `jti` é `bin2hex(random_bytes(16))` (32 hexadecimais) e o formato é validado.
15. **A15 — Payload mínimo (LGPD):** o payload é só codificado, não criptografado. Contém **somente** `iss`, `sub`, `aud`, `exp`, `iat`, `nbf`, `jti`, `ver` (versão do token do usuário, um contador) e, opcionalmente, `scope`. Nada de nome, e-mail, documento ou perfil.

```php
final readonly class Claims
{
    public function __construct(
        public string $issuer,
        public string $subject,          // uuid do usuário
        public array $audience,
        public int $expiresAt,
        public int $issuedAt,
        public ?int $notBefore,
        public string $id,               // jti
        public int $tokenVersion,        // ver
        public array $scopes,
    ) {
    }
}
```

### Chaves (`JwtKey`, `KeySet`, `JwtConfig`)

16. **A16 — Segredo fraco:** ao carregar a config, uma chave HS256 com menos de **32 bytes reais** (depois de decodificar) lança `JwtConfigurationException`. Uma chave Ed25519 precisa ter 64 bytes (secreta) ou 32 (só pública). O `.env.example` traz `JWT_KEYS=` **vazio**, sem segredo de exemplo. Uma config ausente ou inválida derruba a requisição da API com 500 e log `critical`, nunca aceita token.
17. **Uma chave, um algoritmo.** `JwtKey` é `readonly`, com `kid`, `Algorithm` e o material. Só a chave `JWT_ACTIVE_KID` assina; as demais só verificam. Uma chave Ed25519 só pública não assina.

```php
final readonly class JwtKey
{
    public function __construct(
        public string $kid,
        public Algorithm $algorithm,
        #[\SensitiveParameter] private string $material,
    ) {
        // valida kid e tamanho do material; lança JwtConfigurationException
    }
}

$keys = KeySet::fromConfig(require $root . '/config/jwt.php');   // lança se houver chave fraca
$key = $keys->find($kid);                                       // ?JwtKey; kid já validado por regex
```

**Formato no `.env`** (uma linha; base64url não contém `:` nem `,`):

```
JWT_ALGORITHM=HS256                 # algoritmo exigido da chave ativa (checado ao carregar)
JWT_ACTIVE_KID=2026-12
JWT_KEYS=2026-12:HS256:<base64url de 32+ bytes>,2026-06:HS256:<...>
# Ed25519: <kid>:EdDSA:<base64url da chave secreta de 64 bytes>  (ou da pública de 32, só verificação)
JWT_ISSUER=https://app.exemplo.com     # vazio = APP_URL
JWT_AUDIENCE=https://app.exemplo.com/api # vazio = APP_URL/api
JWT_ACCESS_TTL=600
JWT_REFRESH_TTL=1209600
JWT_LEEWAY=30
```

**Rotação de chaves:** (1) adicionar a chave nova em `JWT_KEYS` mantendo a antiga; (2) trocar `JWT_ACTIVE_KID` para a nova; (3) esperar o maior `JWT_ACCESS_TTL` em uso mais o leeway; (4) remover a antiga de `JWT_KEYS`. Refresh tokens não dependem da chave e sobrevivem à rotação.

### Emissão (`JwtEncoder`)

```php
$token = $encoder->encode($claims);   // sempre com a chave ativa: header {"alg", "typ": "at+jwt", "kid"}
```

O encoder não aceita header customizado.

### Refresh token, rotação e roubo

18. **A17 — Valor opaco:** `Base64Url::encode(random_bytes(32))`. O banco guarda `hash('sha256', $token)` em `token_hash` (UNIQUE). Busca pelo hash, sem comparar o valor puro.
19. **A18 — Rotação obrigatória:** cada `refresh` revoga o token usado (`revoked_at`, `replaced_by_id`) e emite um novo da mesma `family_id`. Tudo numa transação (`Database::transaction()`) com **`SELECT ... FOR UPDATE`** na linha (MySQL InnoDB e PostgreSQL), então duas requisições simultâneas com o mesmo token não geram dois pares.
20. **A19 — Reuso detectado:** um token já rotacionado ou revogado que volte a ser usado revoga **a família inteira** e gera `Logger::warning('refresh_token_reuse', ['family' => ..., 'user' => <uuid>])`. A resposta é o 401 genérico.
21. O novo token da rotação ganha `JWT_REFRESH_TTL` inteiro (janela deslizante). Um token rotacionado que já venceu só é rejeitado como vencido.
    - **Reuso** é só o token **rotacionado** (`replaced_by_id` preenchido) usado de novo: a família cai e o log registra `warning`. Um token revogado por logout, logout geral ou queda da família (`replaced_by_id` nulo) é recusado com log `info` (`reason: revoked`), sem alarme falso de roubo. A distinção apareceu no teste ponta a ponta.

```php
$result = $this->db->transaction(function () use ($hash) {
    $row = $this->refreshTokens->findByHashForUpdate($hash);      // SELECT ... FOR UPDATE
    if ($row === null || $this->clock->now() >= $row['expires_at_ts']) {
        return ServiceResult::fail('invalid_refresh', '');
    }
    if ($row['revoked_at'] !== null) {
        $this->refreshTokens->revokeFamily($row['family_id']);
        Logger::warning('refresh_token_reuse', ['family' => $row['family_id']]);
        return ServiceResult::fail('invalid_refresh', '');
    }
    return ServiceResult::ok($this->rotate($row));
});
```

### Revogação de access token

22. **A20 — Denylist:** no `logout`, o `jti` do access token vai para a denylist até o seu `exp`, e o middleware consulta a denylist a cada requisição. **Redis ainda não existe no projeto** (fase futura), então a implementação é a tabela `revoked_access_tokens (jti PK, expires_at)` no banco principal, MySQL ou PostgreSQL, atrás da classe concreta `RevokedAccessTokenRepository` (`add(jti, expiresAt)`, `contains(jti)`, `pruneExpired()`). Quando houver Redis, entra uma classe com os mesmos métodos públicos e TTL = `exp - agora`, e este ADR é atualizado.
23. **`token_version`:** `users.token_version INT NOT NULL DEFAULT 0` vai no access token como `ver`. O middleware já carrega o usuário pelo `sub` (precisa dele para `Authenticate::user()`) e rejeita quando `ver` não bate. **Troca de senha** (perfil, admin ou recuperação) e **logout geral** incrementam o `token_version`, o que invalida na hora todos os access tokens antigos, sem denylist. Como foi implementado:
    - Na troca de senha, o incremento acontece **no mesmo `UPDATE` que grava a senha** (`UserRepository::update`/`updatePassword`). Assim, nenhum caminho de troca de senha, atual ou futuro, esquece de fazê-lo, e as telas de usuário não dependem da config do JWT.
    - Cada refresh token guarda o `token_version` da emissão (`refresh_tokens.token_version`). No refresh, uma versão diferente da do usuário revoga a família e recusa o token. Na prática, todos os refresh tokens anteriores à troca de senha ficam revogados.
    - O logout geral também revoga explicitamente todos os refresh tokens do usuário (`revokeAllForUser`).
    - **Deploy por FTP (caminho alternativo):** as buscas usadas pelo login do painel (`findByEmail`, `findByUuid`, `find`) **não** leem `token_version`, porque nesse caminho o código chega antes da migration 012, e é o login do painel que roda `/admin/atualizar`. O deploy oficial roda `php scripts/migrate.php` logo depois de copiar o código, mas a regra continua valendo para quem usa `/admin/atualizar`. A API usa `findForTokenByUuid`/`findForTokenById`. Entre o upload e a migration, trocar senha falha até a migration rodar. **Usuário excluído:** a FK com `ON DELETE CASCADE` apaga os refresh tokens, e o middleware não encontra o `sub`, então responde 401. O boilerplate não tem "desativar usuário". Um projeto que adicionar esse estado incrementa `token_version` ao desativar.

### Respostas e logs

24. **A21 — Resposta uniforme:** toda falha de autenticação (sem header, `Bearer` vazio, malformado, assinatura, expirado, na denylist, `ver` divergente, usuário inexistente) responde igual:

```
HTTP/1.1 401 Unauthorized
WWW-Authenticate: Bearer error="invalid_token"        (sem header Authorization: só "Bearer", RFC 6750 §3.1)
{"error": {"code": "unauthenticated", "message": "Autenticação necessária."}, "request_id": "a1b2c3d4"}
```

```php
throw new ApiException('unauthenticated', 401, '', [], ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
```

25. **Motivo só no log**, com `jti` e `kid` quando disponíveis (o `kid` só depois de passar na regex). Nunca vão para o log o token, a assinatura, o refresh token ou a chave. Os parâmetros que recebem esses valores levam `#[\SensitiveParameter]`. Níveis: `info` para expirado e na denylist; `warning` para assinatura inválida, header proibido, `alg` divergente, `kid` desconhecido e reuso de refresh. **Nenhuma** exceção de token é engolida sem log.
26. **Login com credencial errada:** mensagem genérica (`invalid_credentials`, 401) e o mesmo custo para e-mail existente e inexistente. Quando o usuário não existe, roda `password_verify()` contra um hash bcrypt fictício constante.

### Rate limit (o `App\Core\RateLimiter` existente)

| Rota | Chave | Limite |
|---|---|---|
| `POST /api/v1/auth/login` | `api-login:<ip>:<sha256(email minúsculo)>` | 5 por 15 min |
| `POST /api/v1/auth/login` | `api-login-ip:<ip>` | 30 por 15 min (contra credential stuffing em vários e-mails) |
| `POST /api/v1/auth/refresh` | `api-refresh:<ip>` | 30 por 15 min |

O e-mail entra na chave como hash, para não gravar dado pessoal em `rate_limits`. Ao estourar o limite: 429 `too_many_requests` + `Retry-After`. Usa `hit()` (atômico), nunca `tooManyAttempts()` antes. O IP é o `REMOTE_ADDR`, como no login do painel.

### Infraestrutura HTTP

- Apache em CGI/FastCGI (comum em hospedagem compartilhada) descarta `Authorization`. Por isso, os dois `.htaccess` repassam o cabeçalho (`E=HTTP_AUTHORIZATION`), e o middleware lê `HTTP_AUTHORIZATION` ou `REDIRECT_HTTP_AUTHORIZATION`.
- CORS **desligado**: a API atende o próprio domínio e clientes nativos. Liberar outra origem exige um novo ADR, porque muda o modelo de CSRF do cookie web.

### Armazenamento no cliente

- O access token **não vai para `localStorage`**: fica em memória no cliente web.
- **Cliente web:** o login pede `"client": "web"`, e o refresh token vai no cookie `refresh_token`, com `HttpOnly; Secure; SameSite=Strict; Path=/api/v1/auth`. O cookie não usa o prefixo `__Host-`, que exige `Path=/`. O Path cobre `refresh` e `logout`, e não `/api/v1/auth/refresh` apenas, para o logout conseguir revogar a família. O token não aparece no corpo.
- **Cliente nativo/mobile** (`"client": "native"`, padrão): o refresh token vem no corpo e volta no corpo do `refresh`.
- **CSRF no refresh por cookie:** quando o refresh token vem do cookie, exige `Origin` igual à origem de `APP_URL` **e** o header `X-Requested-With: fetch`. Sem os dois, 403. Cookie e corpo ao mesmo tempo: 400. Essa é a **única exceção** à regra "API sem cookie" do CLAUDE.md, e só para o refresh token e só nesse Path. Continua sem sessão.

Resposta do login/refresh:

```json
{"data": {"token_type": "Bearer", "access_token": "eyJ...", "expires_in": 600,
          "refresh_token": "...", "refresh_expires_in": 1209600}}
```

(`refresh_token` e `refresh_expires_in` só para `native`.)

### Tabela `refresh_tokens`

```sql
-- MySQL (a versão PostgreSQL usa GENERATED BY DEFAULT AS IDENTITY e TIMESTAMP(0); family_id continua CHAR(36), como users.uuid)
CREATE TABLE refresh_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    family_id CHAR(36) NOT NULL,
    token_version INT NOT NULL,                                      -- versão do usuário na emissão
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    replaced_by_id INT UNSIGNED NULL,
    user_agent VARCHAR(255) NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY refresh_tokens_token_hash_unique (token_hash),
    KEY refresh_tokens_user_id_index (user_id),
    KEY refresh_tokens_family_id_index (family_id),
    KEY refresh_tokens_expires_at_index (expires_at),                -- limpeza dos vencidos
    CONSTRAINT refresh_tokens_user_id_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT refresh_tokens_replaced_by_id_fk FOREIGN KEY (replaced_by_id) REFERENCES refresh_tokens (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Datas em UTC (`gmdate`, `dialect()->utcNow()`), sempre `DATETIME`/`TIMESTAMP(0)`, nunca `TIMESTAMP` do MySQL (limite de 2038).

**LGPD (`ip_address`, `user_agent`):** são dados pessoais. São guardados com a finalidade de segurança (investigar roubo de token e, no futuro, listar "dispositivos conectados"), com base no legítimo interesse/segurança. Mitigações: `user_agent` truncado em 255 caracteres; nenhum dos dois vai para o payload nem para a resposta da API; a retenção acaba junto com o token (a limpeza apaga a linha depois de `expires_at`). Se o projeto filho não precisar disso, as colunas ficam `NULL`.

**Hard delete:** o boilerplate não tem regra de soft delete. Mesmo assim, fica registrado: `refresh_tokens` e `revoked_access_tokens` usam **apagamento físico** de linhas vencidas, porque um token vencido não tem valor de auditoria e guardar a linha só aumenta a retenção de dado pessoal. A limpeza roda na tarefa agendada `jwt:prune` (`schedule.php`, todo dia às 3h20; atualizado em 2026-12-03, quando o deploy passou a ter cron e agendador). `scripts/jwt_prune_tokens.php` faz a mesma limpeza à mão. A limpeza oportunista em ~2% das emissões, do tempo da hospedagem só com FTP, continua como reserva caso o cron falhe, no mesmo modelo do `RateLimiter::cleanupExpired()`.

### Recursos do PHP 8.2

- `readonly class` em `Claims`, `JwtKey`, `JwtConfig`, `TokenPair`.
- Enums backed `Algorithm` (`HS256 = 'HS256'`, `ED_DSA = 'EdDSA'`) e `TokenType` (`ACCESS = 'at+jwt'`).
- `#[\SensitiveParameter]` em todo parâmetro que recebe segredo, chave privada, senha, token ou refresh token.
- `match` sem `default` permissivo (o `default`, quando existe, lança). Retorno `never` nos métodos que só lançam (`fail(): never`).
- `sodium_memzero()` em `jwt_generate_key.php` e nas variáveis locais com chave secreta temporária. Não se aplica a propriedade `readonly`, que não pode ser alterada.

### Escopos (opcional)

O boilerplate não tem papéis. O middleware aceita escopos para o projeto filho que precisar:

```php
$auth->delete('/users/{userUuid}', [ApiUserController::class, 'destroy'], [Authenticate::scopes('users:write')]);
```

A claim `scope` é uma string separada por espaço (RFC 9068). Sem o escopo, a resposta é 403 `forbidden`, e não 401, porque o token é válido. Por padrão, a emissão não coloca escopo.

## Testes

No runner próprio (`scripts/tests/*_test.php`), contra MySQL e PostgreSQL:

- **Unitários:** `Base64Url`, `KeySet`/`JwtKey` (chave fraca, `kid` inválido), `JwtEncoder`/`JwtDecoder` com os ataques **A01–A16** e **A21**. Os tokens forjados são montados à mão no teste (header/payload/assinatura arbitrários).
- **Integração do Service:** emissão, rotação, rotação concorrente (duas conexões, `FOR UPDATE`), reuso → família revogada + log warning (A17–A19), logout (denylist, A20), logout geral e troca de senha (`token_version`).
- **Middleware:** sem header, header malformado, `Bearer` vazio, token válido, token na denylist, `ver` divergente, usuário excluído, escopo ausente (403).
- **Tempo:** `Clock` injetável (`Clock::fixed($ts)`, `->advance($s)`), sem `sleep`.

```php
final class Clock
{
    public static function system(): self;
    public static function fixed(int $timestamp): self;
    public function now(): int;
    public function advance(int $seconds): void;   // só para relógio fixo
}
```

## Qualidade

- Não há PHPStan no projeto: não há Composer, e esta tarefa não introduz um. A checagem é `php -l` em PHP 8.2 em todo arquivo novo ou alterado, mais a suíte completa (inclui `ascii_identifiers_test`, `csrf_forms_test` e `csp_test`). Adotar PHPStan (phar em dev) seria uma decisão separada.
- PSR-12, identificadores em ASCII e em inglês.

## Ordem de entrega

1. Este ADR, `docs/adr/README.md` e o CLAUDE.md (**parar para revisão**).
2. `Base64Url`, `Algorithm`, `TokenType`, `JwtKey`, `KeySet`, `JwtConfig`, `Clock`, exceções + testes.
3. `JwtEncoder`, `JwtDecoder`, `Claims` + testes de ataque.
4. Migrations 010–012 (eram 006–008; renumeradas ao juntar a master, que ganhou 006–009), `RefreshTokenRepository`, `RevokedAccessTokenRepository` + testes.
5. `ApiTokenService` (emissão, rotação, revogação, `token_version` nas trocas de senha) + testes.
6. Middleware `Authenticate`, `AuthController`, `LoginRequest`, rotas, rate limit, cookie web + testes e `curl` ponta a ponta. Atualizar `docs/api.md`.
7. `scripts/jwt_generate_key.php` e `scripts/jwt_prune_tokens.php`; `.env.example`.

Ao fim de cada etapa: suíte em MySQL e PostgreSQL (`--user www-data`), `php -l` e um resumo do que mudou e do que ficou pendente.

## Alternativas descartadas

- **Biblioteca (firebase/php-jwt, lcobucci/jwt):** exige Composer, incompatível com o deploy por FTP.
- **Refresh token como JWT:** não é revogável sem consultar o banco de qualquer forma e expõe claims. O opaco com hash é mais simples e mais seguro.
- **Escolher a verificação pelo `alg` do header:** é a origem de `alg: none` e da confusão de algoritmo.
- **Só denylist, sem `token_version`:** o logout geral teria de listar todos os `jti` vivos do usuário, que não guardamos.
- **Sessão PHP na API:** contraria o desenho stateless de `/api/*` (`docs/api.md`).
