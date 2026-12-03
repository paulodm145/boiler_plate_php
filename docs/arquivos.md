# Arquivos: disco local, S3 e Google Drive

Todo arquivo guardado pela aplicação passa pelo contrato `App\Storage\Disk` e mora num **disco com nome**, declarado em `config/filesystems.php`. O código de negócio não sabe se o arquivo foi para o servidor, para um bucket S3 ou para uma pasta do Google Drive: ele grava e lê pelo nome do disco. As regras que não mudam estão no [ADR 0002](adr/0002-armazenamento-de-arquivos-em-discos.md).

```php
use App\Storage\Storage;

Storage::disk('s3')->put('contratos/2026/12/x.pdf', $arquivoLocal, ['mime' => 'application/pdf']);
Storage::disk($linha['disk'])->exists($linha['path']);
Storage::disk()->delete($linha['path']);   // sem nome: FILESYSTEM_DISK
```

## O que a linha do banco guarda

Só o **nome do disco** e o **caminho relativo** (`contratos/2026/12/<uuid>.pdf`), junto com o tipo, o tamanho e o nome original que o `UploadService` devolve. Nunca uma URL, um id do Drive ou uma chave de bucket com prefixo. Por isso trocar de disco é copiar os arquivos (`scripts/storage-copy.php`) e atualizar a coluna `disk`, sem mexer em caminho nenhum.

Não renomeie um disco que já tem arquivos: as linhas antigas passariam a apontar para um disco que não existe.

## Os discos

| Driver | Onde fica | Download | Observações |
|---|---|---|---|
| `local` | `storage/uploads/` (fora do docroot) | proxy pelo `FileResponse` | implementa `LocalPaths` (`absolutePath()`) |
| `s3` | bucket privado (AWS, MinIO, R2, Wasabi, Spaces) | proxy ou link assinado de até 15 min | implementa `TemporaryUrls` |
| `google` | pasta do Google Drive (`folder_id`) | proxy | pastas espelham o caminho |

O que só alguns discos sabem fazer fica em interfaces separadas. Antes de usar, confira: `if ($disk instanceof LocalPaths)` para precisar de um arquivo no servidor (processar imagem, por exemplo). Para qualquer disco, `$disk->download($path)` devolve um arquivo temporário local, que quem chamou apaga.

## Enviar arquivo de formulário

```php
$result = (new UploadService())->store($_FILES['contrato'] ?? null, 'contratos', 5 * 1024 * 1024, MimeTypes::DOCUMENTS, disk: 's3');
// ok: ['path', 'disk' => 's3', 'mime', 'size', 'original_name', 'pending' => false]
```

Sem `disk:`, vai para `FILESYSTEM_DISK`. Tipo detectado pelo conteúdo, nome `<uuid>.<ext>`, tamanho real: tudo igual ao disco local.

### Sem esperar a rede: `async: true`

Num disco remoto o envio leva o tempo da rede. Com `async: true` o arquivo é gravado no disco local (o de passagem, `filesystems.staging`) no **mesmo caminho**, e um `TransferFileJob` na fila `files` copia para o destino e apaga a cópia local.

```php
$result = $uploads->store($_FILES['foto'] ?? null, 'fotos', 2 * 1024 * 1024, MimeTypes::IMAGES,
    disk: 's3', async: true,
    then: ['job' => PhotoReadyJob::class, 'data' => ['photo_uuid' => $uuid]]);

// grave a linha com disk = 's3' e um status "pendente" enquanto $result->data()['pending'] for true
```

- A linha já nasce com o disco de destino. Enquanto o projeto não marcar a linha como pronta, sirva o arquivo pelo disco de passagem: `Storage::disk($linha['status'] === 'pending' ? config('filesystems.staging') : $linha['disk'])`.
- `then` é um job enfileirado depois da cópia (precisa estender `App\Queue\Job`); é ali que o projeto troca o status. O `TransferFileJob` é idempotente: rodar de novo depois de copiar não dá erro.
- O payload do job só tem nomes de disco e caminho. Credencial nunca vai para a fila.
- O worker precisa escutar a fila `files` (`php scripts/queue-work.php --queue=default,emails,files`).
- O `$timeout` do job é 80 s. Para arquivos grandes em rede lenta, suba o timeout num job próprio e o `QUEUE_RETRY_AFTER` junto (sempre maior).

## Mandar ao navegador

```php
FileResponse::send(new StoredFile(Storage::disk($linha['disk']), $linha['path'], $linha['mime'], $linha['original_name'], inline: true));
```

Padrão: **proxy**. O arquivo passa pela aplicação com `nosniff`, CSP com `sandbox` e o `Content-Disposition` certo; o bucket e o Drive nunca ficam expostos. Confira a permissão antes, como sempre.

Para arquivos grandes no S3, `FileResponse::send($arquivo, redirect: true)` responde **302 para um link assinado de 5 minutos**. O link força o mesmo `Content-Type` e `Content-Disposition` do proxy (SVG e HTML continuam baixando, nunca abrindo). Use só depois de conferir a permissão: quem tem o link baixa até ele expirar. Em disco que não gera link (local, Drive), `redirect: true` cai no proxy.

## Configurar o S3

```dotenv
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=sa-east-1
AWS_BUCKET=meu-bucket
# AWS_ROOT=minha-app            pasta dentro do bucket
# AWS_SSE=AES256                criptografia no servidor
# Compatíveis: AWS_ENDPOINT=https://<conta>.r2.cloudflarestorage.com (R2), http://minio:9000 + AWS_USE_PATH_STYLE_ENDPOINT=true (MinIO)
```

- Bucket **privado** (bloqueio de acesso público ligado). A aplicação não precisa de `ListAllMyBuckets`; precisa de `s3:PutObject`, `GetObject`, `DeleteObject`, `ListBucket` (para `deleteDirectory` e para o `HEAD` responder 404 em vez de 403) e, para multipart, `AbortMultipartUpload`.
- Acima de 64 MB o envio vai em partes de 16 MB (`AWS_MULTIPART_THRESHOLD`, `AWS_MULTIPART_PART_SIZE`). Se uma parte falha, o envio é abortado; ainda assim, ative no bucket a regra de ciclo de vida que apaga envios multipart incompletos após 1 dia.
- `move()` é cópia + exclusão (o S3 não renomeia) e tem o limite de 5 GB do `CopyObject`.

## Configurar o Google Drive

Os arquivos ficam dentro de uma pasta (`GOOGLE_DRIVE_FOLDER_ID`, o final da URL da pasta). Cada segmento do caminho vira uma subpasta e o arquivo leva o último segmento como nome. A aplicação acha arquivos e pastas por uma marca própria (`appProperties`), nunca pelo nome; mexer à mão nos arquivos dentro da pasta não é sincronizado. Essa marca só é visível para o projeto do Google Cloud que a gravou: trocar a conta de serviço ou o cliente OAuth por um de **outro projeto** deixa os arquivos já enviados invisíveis para a aplicação (migre antes com `storage-copy`).

**Conta de serviço** (Google Workspace, Drive compartilhado):

1. No Google Cloud, ative a Google Drive API, crie uma conta de serviço e baixe a chave JSON.
2. Guarde o JSON fora do docroot, por exemplo em `storage/credentials/google.json` (a pasta está no `.gitignore`), com permissão `0640`.
3. Compartilhe a pasta (ou adicione a conta ao Drive compartilhado) com o e-mail da conta de serviço, como editor.

```dotenv
FILESYSTEM_DISK=google
GOOGLE_DRIVE_AUTH=service_account
GOOGLE_DRIVE_CREDENTIALS=storage/credentials/google.json
GOOGLE_DRIVE_FOLDER_ID=1AbC...
# GOOGLE_DRIVE_SHARED_DRIVE_ID=0AbC...   se a pasta está num Drive compartilhado
```

Prefira um Drive compartilhado: arquivos criados pela conta de serviço numa pasta do "Meu Drive" de alguém ocupam a cota da conta de serviço, que é pequena.

**OAuth** (conta Google pessoal):

1. No Google Cloud, crie um cliente OAuth do tipo "App para computador" e ponha `GOOGLE_DRIVE_CLIENT_ID` e `GOOGLE_DRIVE_CLIENT_SECRET` no `.env`.
2. Rode `php scripts/drive-authorize.php --folder="Arquivos da aplicação"`, abra a URL, autorize e cole no terminal o endereço em que o navegador parou.
3. Copie para o `.env` as linhas que o script mostra (`GOOGLE_DRIVE_REFRESH_TOKEN`, `GOOGLE_DRIVE_FOLDER_ID`).

O escopo padrão é `drive.file` no OAuth (a aplicação só enxerga o que ela criou, por isso o script cria a pasta) e `drive` na conta de serviço (que só enxerga o que foi compartilhado com ela). `GOOGLE_DRIVE_SCOPE` troca.

`delete()` apaga de vez. Com `GOOGLE_DRIVE_TRASH=true`, manda para a lixeira (some em 30 dias). Apagar uma pasta com `deleteDirectory()` leva junto o que está dentro.

O token de acesso fica no `Cache::` por até 55 minutos. Refresh token e JSON da conta de serviço são senhas: nunca em log, em payload de job ou no banco.

## Scripts

```bash
php scripts/storage-check.php            # grava, confere, lê, move e apaga um arquivo em cada disco configurado
php scripts/storage-check.php s3 google  # só estes
php scripts/storage-copy.php --from=local --to=s3 [--prefix=contratos] [--dry-run]
mysql -N -e "SELECT path FROM documents WHERE disk = 's3'" app | php scripts/storage-copy.php --from=s3 --to=google
```

O `storage-copy` não apaga a origem e não mexe no banco; pula o que já está no destino com o mesmo tamanho, então dá para rodar de novo depois de uma falha. Com origem local ele percorre a pasta; com origem remota, lê um caminho por linha.

O `doctor.php` confere que o disco padrão existe e que as extensões dos discos remotos configurados estão carregadas (`curl`, `SimpleXML`, `openssl`); o acesso de verdade é com o `storage-check.php`.

## Testes

- `scripts/tests/contracts/disk_contract.php`: `diskContract($nome, fn () => $discoVazio)`, os mesmos casos para todo disco. Um disco novo (Azure, Dropbox) só entra se passar aqui.
- `LocalDisk` sempre; `S3Disk` contra MinIO quando `TEST_S3_ENDPOINT` responde (`docker compose --profile s3 up -d`, depois `-e TEST_S3_ENDPOINT=http://minio:9000 -e TEST_S3_KEY=user -e TEST_S3_SECRET=password12345`); `GoogleDriveDisk` contra uma API do Drive em memória (`scripts/tests/fakes/FakeDriveApi.php`), que não substitui um teste manual com uma conta real.
- Em teste de serviço, troque o disco: `Storage::swap('s3', new LocalDisk(tempDir(), 's3'))` e `Storage::reset()` no `finally`.
