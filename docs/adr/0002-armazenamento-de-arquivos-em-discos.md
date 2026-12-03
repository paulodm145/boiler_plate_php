# ADR 0002: Armazenamento de arquivos em discos (local, S3 e Google Drive)

- **Status:** aceito (2026-12-03)
- **Data:** 2026-12-03
- **Escopo:** todo arquivo guardado pela aplicação (uploads, exportações gravadas, anexos). Não cobre assets em `public/` nem logs.
- **Detalhe de implementação:** `docs/superpowers/specs/2026-12-03-armazenamento-em-nuvem-design.md`.

## Contexto

Hoje os arquivos vão para `storage/uploads` por `App\Storage\LocalDisk`, que implementa a interface `App\Storage\Disk`. O `UploadService` grava, o `StoredFile` descreve o arquivo e o `App\Http\FileResponse` é o único caminho até o navegador. A interface já foi pensada para receber um disco remoto, mas tem um método que só existe em disco local (`absolutePath()`).

Os projetos que nascem deste boilerplate precisam guardar arquivos também no **Amazon S3** (e serviços compatíveis: MinIO, Cloudflare R2, Wasabi, DigitalOcean Spaces) e no **Google Drive**, sem que o código de negócio mude conforme o destino.

Restrições (CLAUDE.md): sem Composer e sem SDK de terceiros, PHP 8.2, extensões nativas (`curl`, `openssl`, `hash`, `json`), MySQL e PostgreSQL.

## Decisão

### Um contrato, vários discos

Todo arquivo guardado é lido e gravado por um **disco** que implementa `App\Storage\Disk`. Os discos são declarados em `config/filesystems.php`, cada um com um nome (`local`, `s3`, `drive`, `backups`...) e um driver (`local`, `s3`, `google_drive`). O código pega o disco pela fachada:

```php
Storage::disk()->put($path, $localFile);          // disco padrão (FILESYSTEM_DISK)
Storage::disk('s3')->exists($path);               // disco pelo nome
Storage::disk($row['disk'])->writeTo($row['path'], $output);   // o disco gravado na linha
```

Padrão igual ao de cache e fila: **Facade (`Storage`) → Manager (`StorageManager`) → contrato (`Disk`) → Adapter (`LocalDisk`, `S3Disk`, `GoogleDriveDisk`)**.

### Regras imutáveis

1. **Arquivo guardado só passa pelo contrato `Disk`.** Fora dos Adapters, nenhum código usa `fopen`, `file_put_contents`, `unlink`, `rename`, `glob` etc. em `storage/uploads` nem chama a API do provedor direto.
2. **A linha guarda o nome do disco e o caminho relativo** (`disk`, `path`), nunca URL, bucket, ID do Drive ou caminho absoluto. Trocar de provedor é mudar a config ou copiar arquivos, não reescrever linhas.
3. **Caminho relativo e seguro em todo disco:** `StoragePath::assertSafe()` em toda operação de todo Adapter. Sem `..`, sem barra inicial, sem byte nulo.
4. **Arquivo é privado por padrão.** Chega ao navegador só por `FileResponse`: ou pelo proxy (a aplicação lê do disco e escreve na resposta, com os cabeçalhos de segurança de hoje) ou por **URL assinada de vida curta** (no máximo 15 minutos), e só em disco que garanta na própria URL o `Content-Type` e o `Content-Disposition` gravados na linha. Nada de bucket público nem de arquivo do Drive compartilhado por link.
5. **Credencial só na config** (`.env` → `config/filesystems.php`). Nunca em log, mensagem de erro, payload de job ou linha do banco. Token de acesso obtido do provedor fica só no cache (`Cache::`), com vida menor que a do token.
6. **Capacidade opcional é interface separada,** checada com `instanceof`: `TemporaryUrls` (URL assinada) e `LocalPaths` (caminho no servidor). O contrato `Disk` só tem o que todo disco consegue fazer. `absolutePath()` sai do `Disk` e vai para `LocalPaths`.
7. **Sem SDK.** S3 (assinatura SigV4) e Google Drive (OAuth 2.0 e API REST v3) são implementados com `curl` e `openssl`, num cliente HTTP próprio e testável (`App\Http\Client`), com timeout e nova tentativa com espera crescente em 429 e 5xx.
8. **Os Adapters passam nas mesmas funções de contrato** (`scripts/tests/contracts/disk_contract.php`). Um Adapter novo só entra se passar nelas.

### Consequências

- `UploadService`, `StoredFile` e `FileResponse` passam a receber o disco pelo nome (`Storage::disk(...)`), sem `new LocalDisk(...)` espalhado.
- Disco remoto deixa o upload mais lento dentro do request. O `UploadService` ganha o modo de envio pela fila (grava no disco local e um job copia para o disco remoto), escolhido na chamada.
- O `FileResponse` entrega por proxy por padrão; URL assinada é opção por chamada, só em disco que a suporte.
- Exclusão no Google Drive é definitiva por padrão (`GOOGLE_DRIVE_TRASH=true` manda para a lixeira).
- O Google Drive aceita os dois modos de autenticação: conta de serviço (Google Workspace, Drive compartilhado) e OAuth com refresh token (conta pessoal).
- O Google Drive não tem caminhos, só IDs. O `GoogleDriveDisk` mantém a ilusão de caminho (pastas espelhando o caminho e o caminho gravado nas propriedades do arquivo); o ID nunca sai do Adapter (regra 2).
- **ADR 0001 não muda:** a proibição de RS256 vale para os tokens da nossa API. A conta de serviço do Google exige que a aplicação **assine** uma asserção RS256 enviada ao Google, o que não toca na verificação dos nossos tokens.
