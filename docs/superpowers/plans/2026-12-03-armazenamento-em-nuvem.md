# Armazenamento em disco local, S3 e Google Drive, plano de implementação

**Goal:** o código de negócio grava e lê arquivos por `Storage::disk($nome)`, e o disco pode ser local, S3 (ou compatível) ou Google Drive, escolhido em `config/filesystems.php`.

**Spec:** `docs/superpowers/specs/2026-12-03-armazenamento-em-nuvem-design.md`. **ADR:** `docs/adr/0002-armazenamento-de-arquivos-em-discos.md` (regras imutáveis).

**Architecture:** Facade `Storage` → `StorageManager` (singleton, um Adapter por nome de disco) → contrato `Disk` → `LocalDisk`, `S3Disk`, `GoogleDriveDisk`. Capacidades opcionais em `TemporaryUrls` e `LocalPaths`. HTTP próprio em `App\Http\Client` sobre `curl`, com `Transport` trocável nos testes.

## Global Constraints

- Sem Composer e sem SDK; só `curl`, `openssl`, `hash`, `json`. PHP 8.2.
- `.env` só em `config/filesystems.php`; o código lê `config('filesystems.*')`.
- Toda operação de todo Adapter passa por `StoragePath::assertSafe()`.
- Credencial e token nunca em log, exceção, payload de job ou banco (ADR 0002, regra 5).
- Os Adapters passam nas mesmas funções de `scripts/tests/contracts/disk_contract.php`.
- Testes unitários sem rede (`FakeTransport`). Integração S3 contra servidor local (`moto_server` aqui, `minio` no compose) quando `TEST_S3_ENDPOINT` responde; senão, pulados.
- Suíte nos dois bancos antes de cada commit; o runner precisa terminar (linha de resumo).

## Tasks

- [ ] **Task 1: contrato e manager.** `Disk` revisado (`put` com `$options`, `download`, sem `absolutePath`), `LocalPaths`, `TemporaryUrls`, `StorageException`, `StorageManager`, fachada `Storage` (`disk`, `swap`, `reset`), `config/filesystems.php`, `LocalDisk` ajustado, `UploadService::store(..., disk:)`, `StoredFile` e `FileResponse` sem `new LocalDisk`. Testes: `diskContract` contra `LocalDisk`; manager (nome desconhecido, driver desconhecido, um Adapter por nome, padrão). Commit `feat(storage): adicionar StorageManager e contrato de disco para nuvem`.
- [ ] **Task 2: cliente HTTP.** `HttpRequest`, `HttpResponse`, `Transport`, `CurlTransport`, `FakeTransport`, `HttpClient` com timeout, nova tentativa com espera exponencial e jitter (429, 5xx, erro de rede; só idempotente ou corpo repetível), corpo de arquivo e saída para stream, log sem segredos. Commit `feat(http): adicionar cliente HTTP sobre curl`.
- [ ] **Task 3: S3.** `S3Signer` (SigV4 com os vetores da AWS), `S3Disk` (Put, Head, Get em stream, Delete, Copy+Delete, ListObjectsV2+DeleteObjects, multipart acima do limite, SSE), `temporaryUrl` com `response-content-type`/`response-content-disposition`, estilo de caminho e host virtual, `FileResponse::send(..., redirect: true)`. Testes: assinador; `S3Disk` com `FakeTransport`; `diskContract` contra o servidor local; compose com `minio` (perfil `s3`). Commit `feat(storage): adicionar disco S3 com assinatura SigV4`.
- [ ] **Task 4: Google Drive.** `GoogleAccessToken` (conta de serviço com JWT RS256 e OAuth com refresh token, em cache), `GoogleDriveDisk` (pastas espelhando o caminho, `appProperties.app_path`, multipart e resumable, Drive compartilhado, exclusão definitiva ou lixeira), `FakeDriveApi` para os testes, `scripts/drive-authorize.php`. Testes: `diskContract` contra o fake; token das duas formas. Commit `feat(storage): adicionar disco Google Drive`.
- [ ] **Task 5: fila, scripts e docs.** `TransferFileJob` e `UploadService::store(..., async: true)`; `scripts/storage-check.php`, `scripts/storage-copy.php`; checagem no doctor; `docs/arquivos.md`; CLAUDE.md (seção de arquivos e config); `.env.example`. Commit `feat(storage): adicionar envio pela fila e scripts de disco`.
- [ ] **Task 6:** suíte nos dois bancos, teste manual com o servidor S3 local (upload, download por proxy e por URL assinada, cópia entre discos), PR.
