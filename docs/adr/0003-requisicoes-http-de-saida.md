# ADR 0003: Requisições HTTP de saída por uma ferramenta só

- **Status:** aceito (2026-12-04)
- **Data:** 2026-12-04
- **Escopo:** toda requisição HTTP ou HTTPS que a aplicação faz a outro servidor (APIs, S3, Google Drive, consulta de CEP, webhooks). Não cobre SMTP (PHPMailer, em `lib/`) nem Redis (extensão `redis`).
- **Detalhe de implementação:** `docs/http.md` e a seção 10 de `docs/superpowers/specs/2026-12-03-datagrid-e-formularios-design.md`.

## Contexto

O armazenamento em nuvem (ADR 0002, regra 7) trouxe um cliente HTTP próprio em `App\Http\Client`: `HttpClient` (nova tentativa com espera crescente em 429, 5xx e erro de rede), `CurlTransport` (a única peça que fala com a extensão `curl`) e `FakeTransport` (testes sem rede). Ele é de baixo nível: quem chama monta um `HttpRequest` à mão.

Os próximos recursos (proxy de CEP, integrações dos projetos que nascem deste boilerplate) vão precisar de mais chamadas externas. Sem uma regra, cada um tenderia a escrever o seu `curl_init()`, com timeout, TLS, log e testes diferentes.

## Decisão

Toda requisição de saída usa a fachada `App\Http\Client\Http` (construtor fluente `PendingRequest`) ou, para corpo em arquivo e download direto para stream, o `HttpClient` de baixo nível. Os dois passam pelo mesmo transporte do processo (`Http::transport()`), e `Http::fake()` troca esse transporte nos testes.

```php
$response = Http::timeout(3)->acceptJson()->get('https://viacep.com.br/ws/29100000/json/');
$response = Http::baseUrl('https://api.exemplo.com')->withToken($token)->post('/v1/pedidos', ['total' => 1000]);
```

### Regras imutáveis

1. **Uma porta de saída.** `curl_*`, `fsockopen`, `stream_socket_client` e `file_get_contents`/`fopen`/`file`/`readfile`/`copy` com URL `http(s)` só aparecem em `App\Http\Client\CurlTransport`. `scripts/tests/http_usage_test.php` falha a suíte se aparecerem em `app/`, `config/`, `public/`, `routes.php`, `schedule.php` ou `scripts/*.php` (o runner `scripts/test_install.php` é a exceção: sobe e sonda servidores locais de teste).
2. **TLS verificado sempre.** Não existe opção para desligar a verificação do certificado ou do host.
3. **Timeout sempre.** Padrão em `config/http.php`, ajustável por requisição; nunca infinito.
4. **Sem seguir redirect.** Um 3xx volta para quem chamou, que decide.
5. **Só `http` e `https`.**
6. **Nada sensível no log.** Log e mensagem de erro levam método e URL sem query string; nunca cabeçalhos nem corpo.
7. **Testes não vão à rede.** Usam `Http::fake()` ou `FakeTransport`. A exceção são os testes de integração que dependem de um serviço local opcional (servidor `php -S` do runner, MinIO), que são pulados quando ele não responde.

## Consequências

- `HttpClient` sem transporte explícito resolve o transporte no envio, então `Http::fake()` intercepta também S3 e Google Drive.
- `allow_url_fopen = Off` no PHP do Docker reforça a regra 1 no ambiente de desenvolvimento; é recomendado também em produção.
- Uma URL que vem do usuário (webhook configurável, por exemplo) continua sujeita a SSRF: validar o destino é responsabilidade de quem chama.
