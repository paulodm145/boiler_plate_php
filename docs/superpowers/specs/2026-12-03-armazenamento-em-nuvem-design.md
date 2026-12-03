# Armazenamento de arquivos em nuvem: S3 e Google Drive (design)

Data: 2026-12-03. Decisão e regras imutáveis: `docs/adr/0002-armazenamento-de-arquivos-em-discos.md`. Esta spec detalha a implementação.

## Intenção

Um projeto escolhe, por configuração, onde cada tipo de arquivo mora (disco local, S3 ou Google Drive) e o código de negócio não muda: o `UploadService`, os Services e o `FileResponse` falam só com o contrato `Disk`, pelo nome do disco gravado na linha.

```php
// config/filesystems.php
'default' => 'local',
'disks' => [
    'local'   => ['driver' => 'local', 'root' => 'storage/uploads'],
    's3'      => ['driver' => 's3', 'bucket' => ..., 'region' => ..., 'key' => ..., 'secret' => ...],
    'drive'   => ['driver' => 'google_drive', 'auth' => 'service_account', 'folder_id' => ...],
    'backups' => ['driver' => 's3', 'bucket' => 'empresa-backups', ...],   // dois discos no mesmo driver
],
```

```php
$result = $uploads->store($_FILES['contract'] ?? null, 'contracts', 5 * 1024 * 1024, MimeTypes::DOCUMENTS, disk: 's3');
// ok: ['path' => 'contracts/2026/12/<uuid>.pdf', 'disk' => 's3', ...]  → grava na linha

FileResponse::send(new StoredFile(Storage::disk($row['disk']), $row['path'], $row['mime'], $row['original_name']));
```

## Padrão

Igual ao de cache, fila e lock (spec de drivers): **Facade → Manager → contrato → Adapter**.

```
Storage::disk('s3')            Facade       API estática; nome do disco ou o padrão
   │
StorageManager::disk('s3')     Manager      lê config/filesystems.php, cria e guarda um Adapter por nome
   │
Disk (interface)               Contrato     o que todo disco faz
   ├── LocalDisk               Adapter      sistema de arquivos (já existe)
   ├── S3Disk                  Adapter      API S3 com SigV4 (AWS e compatíveis)
   └── GoogleDriveDisk         Adapter      API do Drive v3
```

Capacidades opcionais, em interfaces separadas (ADR 0002, regra 6):

| Interface | Quem implementa | Uso |
|---|---|---|
| `TemporaryUrls` | `S3Disk` | `FileResponse` pode redirecionar (302) para uma URL assinada em vez de servir o arquivo pela aplicação |
| `LocalPaths` | `LocalDisk` | `absolutePath()`, para quem precisa de um arquivo no servidor (ex.: anexar ao e-mail sem ler para a memória) |

## Contrato `Disk` (revisado)

```php
interface Disk
{
    public function name(): string;

    /** Copia o arquivo local $localFile para $path (o local fica). Sobrescreve. */
    public function put(string $path, string $localFile, array $options = []): void;   // options: ['mime' => 'application/pdf']

    public function exists(string $path): bool;

    /** Tamanho em bytes, ou null se nao existe. */
    public function size(string $path): ?int;

    /** Apagar o que nao existe nao e erro. */
    public function delete(string $path): void;

    /** false se a origem nao existe ou nao deu para mover (a origem fica). */
    public function move(string $from, string $to): bool;

    /** Apaga tudo sob a pasta $prefix (inexistente e ignorada). */
    public function deleteDirectory(string $prefix): void;

    /** Copia o conteudo para $stream (ex.: php://output). false se o arquivo nao existe. */
    public function writeTo(string $path, $stream): bool;

    /** Baixa para um arquivo temporario local e devolve o caminho; quem chama apaga. null se nao existe. */
    public function download(string $path): ?string;
}
```

Mudanças em relação ao contrato de hoje:
- `absolutePath()` sai do contrato e vai para `LocalPaths` (só existe em disco local).
- `put()` ganha `$options` (`mime`), porque S3 e Drive gravam o tipo junto com o arquivo.
- `download()` entra para quem precisa processar o arquivo (gerar miniatura, ler planilha), sem saber se ele é local.
- Falha inesperada (rede, permissão, cota) continua sendo **exceção** (`StorageException`, com o nome do disco e sem credencial na mensagem). "Não existe" nunca é exceção.

## Configuração

`config/filesystems.php` lê o `.env` (regra do projeto):

| `.env` | Disco | Observação |
|---|---|---|
| `FILESYSTEM_DISK` | padrão | `local` |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | `s3` | credenciais |
| `AWS_DEFAULT_REGION`, `AWS_BUCKET` | `s3` | região e bucket |
| `AWS_ENDPOINT` | `s3` | vazio = AWS; preenchido = compatível (MinIO, R2, Wasabi, Spaces) |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `s3` | `true` para MinIO e alguns compatíveis |
| `AWS_ROOT` | `s3` | prefixo opcional dentro do bucket (`app1/`) |
| `GOOGLE_DRIVE_AUTH` | `drive` | `service_account` ou `oauth` |
| `GOOGLE_DRIVE_CREDENTIALS` | `drive` | caminho do JSON da conta de serviço (fora da pasta web) |
| `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REFRESH_TOKEN` | `drive` | modo `oauth` |
| `GOOGLE_DRIVE_FOLDER_ID` | `drive` | pasta raiz da aplicação no Drive |
| `GOOGLE_DRIVE_SHARED_DRIVE_ID` | `drive` | Drive compartilhado (obrigatório com conta de serviço) |

Mais discos com o mesmo driver: o projeto copia o bloco em `config/filesystems.php` com outro prefixo de variáveis, como já é feito com as conexões de banco.

## Cliente HTTP (`App\Http\Client`)

Pequeno, sobre `curl`, sem dependência:
- `HttpClient::send(HttpRequest): HttpResponse` com corpo em string, em arquivo (upload sem carregar na memória: `CURLOPT_INFILE`) ou para um stream (download direto para `php://output` ou um arquivo).
- Timeouts de conexão e total configuráveis; TLS sempre verificado.
- Nova tentativa com espera exponencial e jitter em 429, 500, 502, 503, 504 e erro de rede, até 3 tentativas, só para requisições idempotentes ou com corpo repetível.
- `Transport` como interface: `CurlTransport` em produção, `FakeTransport` nos testes (respostas gravadas e registro das requisições). Nenhum teste unitário acessa a rede.
- Log sem cabeçalho `Authorization`, sem `X-Amz-Signature` e sem query string assinada.

## S3 (`S3Disk`)

- **Assinatura SigV4** própria (`S3Signer`), testada com os vetores de teste publicados pela AWS.
- Operações: `PutObject` (com `Content-Type` e `x-amz-content-sha256` calculado do arquivo), `HeadObject` (`exists`/`size`), `GetObject` (stream), `DeleteObject`, `CopyObject` + `DeleteObject` (`move`), `ListObjectsV2` + `DeleteObjects` em lotes de 1000 (`deleteDirectory`).
- **Arquivos grandes:** acima de `AWS_MULTIPART_THRESHOLD` (padrão 64 MB) o `put()` usa multipart upload em partes de 16 MB, com `AbortMultipartUpload` se falhar no meio. Limite de 5 TB do S3.
- **URL assinada** (`TemporaryUrls::temporaryUrl($path, $expiresIn, $downloadName, $mime, $inline)`): `GET` pré-assinado com `response-content-type` e `response-content-disposition` na própria URL, garantindo o tipo e o nome gravados na linha (ADR 0002, regra 4). Máximo 15 minutos.
- Compatíveis: endpoint configurável e estilo de caminho (`https://endpoint/bucket/key`) ou de host virtual (`https://bucket.endpoint/key`).
- Criptografia no servidor: `x-amz-server-side-encryption: AES256` por padrão (`AWS_SSE`, vazio desliga para compatíveis que não aceitam).

## Google Drive (`GoogleDriveDisk`)

### Autenticação

| Modo | Para quem | Como |
|---|---|---|
| `service_account` | Google Workspace | JWT RS256 assinado com a chave da conta de serviço (`openssl_sign`), trocado por access token em `oauth2.googleapis.com/token`. **Conta de serviço não tem cota no "Meu Drive":** os arquivos precisam ir para um **Drive compartilhado** do qual ela é membro. |
| `oauth` | conta pessoal (Gmail) ou Workspace sem Drive compartilhado | refresh token de um usuário, obtido uma vez por `php scripts/drive-authorize.php` (abre o consentimento e imprime o refresh token para o `.env`), trocado por access token quando precisa. |

- Escopo mínimo: `https://www.googleapis.com/auth/drive.file` (só os arquivos criados pela aplicação) no modo `oauth`; `drive` só quando a pasta raiz já existe e foi criada por outra pessoa.
- O access token (1 h) fica em `Cache::` por 55 minutos; nunca em log.

### Caminhos num serviço sem caminhos

O Drive identifica arquivos por ID, e duas pastas podem ter o mesmo nome. O Adapter mantém a ilusão de caminho assim:
- **Pastas espelham o caminho** a partir de `GOOGLE_DRIVE_FOLDER_ID` (`contracts/2026/12/`), criadas sob demanda, para quem abrir o Drive ver a mesma organização.
- **Cada arquivo e pasta guarda o caminho completo** nas `appProperties` (`app_path`, privadas da aplicação). Achar pelo caminho é uma consulta só: `appProperties has { key='app_path' and value='<caminho>' } and trashed = false`.
- IDs de pasta ficam em `Cache::` (`drive:<disco>:folder:<caminho>`), para não consultar a cada upload.
- Nome duplicado (alguém criou à mão) não confunde a aplicação, porque a busca é pelo `app_path`, não pelo nome.

### Operações

- `put`: upload `multipart` até 5 MB; acima disso, **resumable upload** em partes de 8 MB, retomando do último byte confirmado se a conexão cair. Sobrescrever = atualizar o conteúdo do mesmo arquivo (`PATCH .../upload`), mantendo o ID.
- `exists`/`size`: `files.list` pelo `app_path`, com `fields=files(id,size)`.
- `writeTo`/`download`: `files.get?alt=media`, direto para o stream.
- `delete`: `files.delete` (definitivo, não vai para a lixeira; `GOOGLE_DRIVE_TRASH=true` manda para a lixeira).
- `move`: troca `parents` e `appProperties.app_path` numa chamada.
- `deleteDirectory`: acha a pasta pelo `app_path` e apaga a pasta (o Drive apaga o conteúdo junto).
- Todas as chamadas com `supportsAllDrives=true` e, no Drive compartilhado, `corpora=drive&driveId=...`.
- Sem URL assinada: o Drive não tem uma URL temporária privada que force cabeçalhos. Download sempre pelo proxy do `FileResponse`.

## Integração com o que já existe

- **`StorageManager`** registrado como `singleton` em `app/bindings.php`; `Storage::swap('s3', $fake)` e `Storage::reset()` nos testes.
- **`UploadService::store(..., disk: 'nome')`**: padrão `config('filesystems.default')`. Com `async: true`, grava no disco local de passagem e enfileira `TransferFileJob` (copia para o disco de destino e apaga a cópia local); a linha nasce já com o disco de destino e um `status` que o projeto acompanha. Quem não precisa continua síncrono.
- **`FileResponse::send($file, redirect: true)`**: se o disco implementa `TemporaryUrls`, responde 302 para a URL assinada; senão, proxy como hoje. O padrão continua sendo o proxy (o arquivo nunca sai do domínio da aplicação).
- **`scripts/storage-check.php`**: para cada disco configurado, grava, lê, mede, move e apaga um arquivo de teste (`.healthcheck/<uuid>`). Entra no `doctor.php` como checagem opcional.
- **`scripts/storage-copy.php --from=local --to=s3 [--prefix=contracts/]`**: copia arquivos entre discos (migração), sem apagar a origem e sem mexer nas linhas do banco.

## Testes

- **Contrato reutilizável** `diskContract(string $label, callable $makeDisk)` em `scripts/tests/contracts/disk_contract.php`: put/exists/size/writeTo/download/delete/move/deleteDirectory, sobrescrita, arquivo vazio, binário com bytes nulos, nome com acento e espaço, caminho inseguro recusado.
  - `LocalDisk`: sempre.
  - `S3Disk`: contra **MinIO** quando `TEST_S3_ENDPOINT` responde (serviço `minio` no compose, perfil `s3`); senão pulado.
  - `GoogleDriveDisk`: contra um **fake da API do Drive** em memória (`FakeDriveTransport`), que implementa só o subconjunto usado (files.list com `appProperties`, create, update, get media, delete, uploads multipart e resumable). Uma checagem manual com conta real fica no plano.
- `S3Signer` com os vetores de teste da AWS (canonical request, string to sign, assinatura, URL pré-assinada).
- Cliente HTTP: novas tentativas, backoff, corpo de arquivo e stream, com `FakeTransport`.
- Token do Drive: asserção RS256 verificável com a chave pública da conta de serviço de teste; cache do token; refresh no modo `oauth`.

## Fases

1. Contrato revisado (`LocalPaths`, `put` com opções, `download`), `StorageManager`/`Storage`, `config/filesystems.php`, `LocalDisk` passando no contrato, `UploadService`/`FileResponse` usando o manager.
2. Cliente HTTP com `curl`, retry e `FakeTransport`.
3. `S3Disk` + `S3Signer` + URL assinada + multipart; MinIO no compose; contrato contra MinIO.
4. `GoogleDriveDisk` + autenticação (conta de serviço e OAuth) + `FakeDriveTransport`; `scripts/drive-authorize.php`.
5. Upload pela fila (`TransferFileJob`), `storage-check.php`, `storage-copy.php`, doctor, docs (`docs/arquivos.md`), CLAUDE.md.

## Não-objetivos

- Listar arquivos de uma pasta para o usuário navegar (`listContents`). Os arquivos são achados pelo caminho gravado na linha.
- Arquivos públicos (bucket ou link do Drive abertos).
- Outros provedores (Azure Blob, Google Cloud Storage, Dropbox, OneDrive). O contrato permite somar depois.
- Sincronizar o que alguém mudar à mão no Drive ou no bucket.
- Versionamento de arquivos e lixeira próprios.

## Decisões a confirmar com o dono

- **Autenticação do Drive:** suportar os dois modos (`service_account` com Drive compartilhado e `oauth` com refresh token) ou só um. A conta de serviço é o caminho recomendado pelo Google para servidor, mas só funciona com Google Workspace; para conta pessoal, só `oauth`.
- **Envio pela fila** já na primeira entrega (fase 5) ou só o envio síncrono.
- **Proxy ou URL assinada** como padrão do `FileResponse` no S3 (a spec propõe proxy como padrão, URL assinada por opção).
- **Exclusão no Drive:** definitiva (proposta) ou para a lixeira.
