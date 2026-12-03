<?php

namespace App\Services\Client;

use App\Cache\Cache;
use App\Core\Logger;
use App\Database\Page;
use App\Helpers\Br\Date;
use App\Helpers\MoneyFormat;
use App\Helpers\Export\Export;
use App\Http\ListQuery;
use App\Mail\ClientWelcomeMail;
use App\Mail\Mailer;
use App\Models\Client;
use App\Repositories\ClientRepository;
use App\Services\ServiceResult;
use App\Services\Storage\UploadService;
use App\Storage\MimeTypes;
use App\Storage\Storage;
use App\Storage\StoredFile;
use Throwable;

/**
 * Regras de cliente do admin. Recebe dados ja validados no formato
 * (StoreClientRequest/UpdateClientRequest) e cuida do resto:
 *
 * - CPF/CNPJ unico (de novo aqui: corrida e chamadas fora do formulario);
 * - contrato (PDF ou imagem) no disco padrao (FILESYSTEM_DISK: local, s3 ou google),
 *   com o arquivo antigo apagado so depois do commit;
 * - e-mail de boas-vindas pela fila (so depois do commit, se houver e-mail);
 * - totais do painel no cache, esquecidos a cada mudanca.
 */
final class ClientService
{
    public const TOTALS_CACHE_KEY = 'clients:totals';
    public const CONTRACT_MAX_BYTES = 5 * 1024 * 1024;
    public const CONTRACT_TYPES = MimeTypes::DOCUMENTS + ['image/jpeg' => 'jpg', 'image/png' => 'png'];

    private const UPLOAD_MESSAGES = [
        'file_too_large' => 'O contrato passa de 5 MB.',
        'invalid_type' => 'O contrato precisa ser PDF, JPG ou PNG.',
        'upload_failed' => 'Não foi possível receber o contrato. Tente de novo.',
        'could_not_save' => 'Não foi possível guardar o contrato. Tente de novo.',
    ];

    private ClientRepository $clients;
    private UploadService $uploads;

    public function __construct(?ClientRepository $clients = null, ?UploadService $uploads = null)
    {
        $this->clients = $clients ?? new ClientRepository();
        $this->uploads = $uploads ?? new UploadService();
    }

    public function list(ListQuery $list, string $personType = ''): Page
    {
        return $this->clients->paginate($list, $personType);
    }

    /** Cliente pelo uuid publico, sem id interno. */
    public function find(string $uuid): ?array
    {
        $client = $this->clients->findByUuid($uuid);

        if ($client === null) {
            return null;
        }

        unset($client['id']);

        return $client;
    }

    /** Totais do painel, 10 minutos no cache (driver do CACHE_DRIVER: banco ou Redis). */
    public function totals(): array
    {
        return Cache::remember(self::TOTALS_CACHE_KEY, 600, fn (): array => $this->clients->totals());
    }

    /**
     * @param array $data validado e transformado pelo StoreClientRequest
     * @param array|null $contract entrada de $_FILES (ou null)
     */
    public function create(array $data, ?array $contract = null): ServiceResult
    {
        if ($this->clients->findByDocument($data['document']) !== null) {
            return $this->documentTaken($data['person_type']);
        }

        $upload = $this->storeContract($contract);

        if (!$upload->isOk()) {
            return $upload;
        }

        $file = $upload->data();

        try {
            $created = $this->clients->database()->transaction(function () use ($data, $file): array {
                $created = $this->clients->create($this->columns($data) + $this->contractColumns($file));
                $this->afterChange();

                if (($data['email'] ?? null) !== null) {
                    Mailer::queue((new ClientWelcomeMail($data['name']))->to($data['email'], $data['name']));
                }

                return $created;
            });
        } catch (Throwable $e) {
            $this->deleteFile($file);

            throw $e;
        }

        return ServiceResult::ok($created);
    }

    /**
     * @param bool $removeContract marcar "remover contrato" no formulario (sem enviar outro)
     */
    public function update(string $uuid, array $data, ?array $contract = null, bool $removeContract = false): ServiceResult
    {
        $client = $this->clients->findByUuid($uuid);

        if ($client === null) {
            return ServiceResult::fail('not_found');
        }

        $owner = $this->clients->findByDocument($data['document']);

        if ($owner !== null && (int) $owner['id'] !== (int) $client['id']) {
            return $this->documentTaken($data['person_type']);
        }

        $upload = $this->storeContract($contract);

        if (!$upload->isOk()) {
            return $upload;
        }

        $file = $upload->data();
        $values = $this->columns($data);
        $old = $this->fileOf($client);

        if ($file !== null || $removeContract) {
            $values += $this->contractColumns($file);
        } else {
            $old = null;   // contrato mantido
        }

        try {
            $this->clients->database()->transaction(function () use ($client, $values, $old): void {
                $this->clients->update((int) $client['id'], $values);
                $this->afterChange();

                if ($old !== null) {
                    $this->clients->database()->afterCommit(fn () => $this->deleteFile($old));
                }
            });
        } catch (Throwable $e) {
            $this->deleteFile($file);

            throw $e;
        }

        return ServiceResult::ok($this->find($uuid));
    }

    public function delete(string $uuid): ServiceResult
    {
        $client = $this->clients->findByUuid($uuid);

        if ($client === null) {
            return ServiceResult::fail('not_found');
        }

        $this->clients->database()->transaction(function () use ($client): void {
            $this->clients->delete((int) $client['id']);
            $this->afterChange();
            $this->clients->database()->afterCommit(fn () => $this->deleteFile($this->fileOf($client)));
        });

        return ServiceResult::ok();
    }

    /** O contrato para o FileResponse, ou null se o cliente nao existe ou nao tem contrato. */
    public function contract(string $uuid): ?StoredFile
    {
        $client = $this->clients->findByUuid($uuid);
        $file = $client === null ? null : $this->fileOf($client);

        if ($file === null) {
            return null;
        }

        return new StoredFile(
            Storage::disk($file['disk']),
            $file['path'],
            (string) $client['contract_mime'],
            (string) $client['contract_name'],
            inline: true
        );
    }

    /**
     * Linhas da exportacao (CSV, Excel, PDF), com os mesmos filtros da listagem.
     * A decisao do que sai no arquivo e daqui; o controller so escolhe o formato.
     *
     * @return array{header: list<string>, rows: list<list<mixed>>, raw: list<list<mixed>>}
     */
    public function exportRows(string $search, string $personType = ''): array
    {
        $header = ['Nome', 'Tipo', 'CPF/CNPJ', 'E-mail', 'Telefone', 'Limite de crédito', 'Cadastrado em'];
        $rows = [];
        $raw = [];

        foreach ($this->clients->export($search, $personType) as $client) {
            $base = [
                $client['name'],
                $client['person_type'] === Client::COMPANY ? 'Pessoa jurídica' : 'Pessoa física',
                $client['document'],
                (string) $client['email'],
                (string) $client['phone'],
            ];
            $created = substr((string) $client['created_at'], 0, 10);
            // Texto pronto (CSV, PDF) e valores tipados (XLSX: dinheiro em reais, data ISO).
            $rows[] = array_merge($base, [MoneyFormat::format((int) $client['credit_limit_cents']), (string) Date::format($created)]);
            $raw[] = array_merge($base, [((int) $client['credit_limit_cents']) / 100, $created]);
        }

        return ['header' => $header, 'rows' => $rows, 'raw' => $raw];
    }

    private function documentTaken(string $personType): ServiceResult
    {
        return ServiceResult::fail(
            'document_taken',
            $personType === Client::COMPANY ? 'Já existe um cliente com este CNPJ.' : 'Já existe um cliente com este CPF.'
        );
    }

    /** ok(null) sem arquivo; ok([path, disk, mime, size, original_name]) com; fail(contract_invalid). */
    private function storeContract(?array $contract): ServiceResult
    {
        if ($contract === null || ($contract['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ServiceResult::ok(null);
        }

        $result = $this->uploads->store($contract, 'clients/contracts', self::CONTRACT_MAX_BYTES, self::CONTRACT_TYPES);

        if (!$result->isOk()) {
            return ServiceResult::fail('contract_invalid', self::UPLOAD_MESSAGES[$result->code()] ?? self::UPLOAD_MESSAGES['upload_failed']);
        }

        return $result;
    }

    /** Colunas editaveis a partir dos dados do FormRequest. */
    private function columns(array $data): array
    {
        return [
            'person_type' => $data['person_type'],
            'name' => $data['name'],
            'document' => $data['document'],
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'cep' => $data['cep'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
            'credit_limit_cents' => (int) ($data['credit_limit_cents'] ?? 0),
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function contractColumns(?array $file): array
    {
        return [
            'contract_disk' => $file['disk'] ?? null,
            'contract_path' => $file['path'] ?? null,
            'contract_mime' => $file['mime'] ?? null,
            'contract_size' => $file['size'] ?? null,
            'contract_name' => $file['original_name'] ?? null,
        ];
    }

    /** @return array{disk: string, path: string}|null */
    private function fileOf(array $client): ?array
    {
        if (($client['contract_path'] ?? null) === null || ($client['contract_disk'] ?? null) === null) {
            return null;
        }

        return ['disk' => (string) $client['contract_disk'], 'path' => (string) $client['contract_path']];
    }

    /** Arquivo que nao serve mais. Falha so vai para o log: a linha ja foi gravada. */
    private function deleteFile(?array $file): void
    {
        if ($file === null) {
            return;
        }

        try {
            Storage::disk($file['disk'])->delete($file['path']);
        } catch (Throwable $e) {
            Logger::warning('Nao foi possivel apagar o contrato antigo', ['disk' => $file['disk'], 'path' => $file['path'], 'error' => $e->getMessage()]);
        }
    }

    /** Totais do painel mudam com qualquer escrita: esquece o cache depois do commit. */
    private function afterChange(): void
    {
        $this->clients->database()->afterCommit(static fn () => Cache::forget(self::TOTALS_CACHE_KEY));
    }
}
