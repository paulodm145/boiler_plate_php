<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\ErrorPage;
use App\Core\InstallState;
use App\Core\View;
use App\Helpers\Export\CsvExport;
use App\Helpers\Export\PdfExport;
use App\Helpers\Export\XlsxExport;
use App\Http\FileResponse;
use App\Http\Flash;
use App\Http\ListQuery;
use App\Http\Redirect;
use App\Http\Requests\ClientRequest;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Repositories\ClientRepository;
use App\Services\Client\ClientService;
use App\Validation\ValidationException;

/**
 * CRUD de clientes: listagem paginada com busca textual e filtro por tipo,
 * formulario com mascaras BR e contrato em anexo, exportacao em CSV/Excel/PDF.
 * So fluxo HTTP; as regras ficam no ClientService.
 */
final class AdminClientController
{
    public function __construct(private ClientService $clients)
    {
    }

    public function index(): void
    {
        $list = ListQuery::fromRequest(ClientRepository::SORTABLE, 'name');
        $type = self::typeFilter();
        $data = ['page' => $this->clients->list($list, $type), 'list' => $list, 'type' => $type];

        if ($list->isPartial()) {
            View::render('admin/partials/clients-table', $data);

            return;
        }

        View::render('admin/clients', $data + ['totals' => $this->clients->totals()] + $this->shell('Clientes | Admin'));
    }

    public function create(): void
    {
        View::render('admin/client-form', ['client' => self::blank(), 'isNew' => true] + $this->shell('Novo cliente | Admin'));
    }

    public function store(): void
    {
        $data = StoreClientRequest::validate();
        $result = $this->clients->create($data, $_FILES['contract'] ?? null);

        if (!$result->isOk()) {
            throw ValidationException::withMessages([self::errorField($result->code(), $data) => $result->message()], $_POST, '/admin/clients/create');
        }

        Flash::success('Cliente cadastrado.');
        Redirect::to('/admin/clients');
    }

    public function edit(string $clientUuid): void
    {
        $client = $this->clients->find($clientUuid);

        if ($client === null) {
            ErrorPage::notFound();

            return;
        }

        View::render('admin/client-form', ['client' => $client, 'isNew' => false] + $this->shell('Editar cliente | Admin'));
    }

    public function update(string $clientUuid): void
    {
        $request = new UpdateClientRequest($clientUuid);
        $data = $request->validated();
        $result = $this->clients->update($clientUuid, $data, $_FILES['contract'] ?? null, $data['remove_contract']);

        if ($result->code() === 'not_found') {
            ErrorPage::notFound();

            return;
        }

        if (!$result->isOk()) {
            throw ValidationException::withMessages([self::errorField($result->code(), $data) => $result->message()], $_POST, $request->redirectTo());
        }

        Flash::success('Cliente atualizado.');
        Redirect::to('/admin/clients');
    }

    public function delete(string $clientUuid): void
    {
        if ($this->clients->delete($clientUuid)->code() === 'not_found') {
            ErrorPage::notFound();

            return;
        }

        Flash::success('Cliente excluído.');
        Redirect::to('/admin/clients');
    }

    /** Contrato pelo proxy do FileResponse (o disco, local ou nuvem, nunca fica exposto). */
    public function contract(string $clientUuid): void
    {
        $file = $this->clients->contract($clientUuid);

        if ($file === null) {
            ErrorPage::notFound();

            return;
        }

        FileResponse::send($file);
    }

    /** /admin/clients/export/{format}: os mesmos filtros (q, type) da listagem. */
    public function export(string $format): void
    {
        $search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        $export = $this->clients->exportRows($search, self::typeFilter());
        $name = 'clientes-' . gmdate('Y-m-d');

        match ($format) {
            'csv' => (new CsvExport($export['header'], $export['rows']))->download($name),
            'xlsx' => (new XlsxExport($export['header'], $export['raw']))->types([5 => 'money', 6 => 'date'])->download($name),
            'pdf' => (new PdfExport($export['header'], $export['rows']))
                ->title('Clientes')
                ->subtitle(count($export['rows']) . ' cliente(s)' . ($search !== '' ? ' — busca: ' . $search : ''))
                ->landscape()
                ->alignRight([5])
                ->download($name),
            default => ErrorPage::notFound(),
        };
    }

    private static function typeFilter(): string
    {
        $type = $_GET['type'] ?? '';

        return in_array($type, ['pf', 'pj'], true) ? $type : '';
    }

    private static function errorField(?string $code, array $data): string
    {
        return $code === 'contract_invalid' ? 'contract' : ClientRequest::documentField($data['person_type']);
    }

    private static function blank(): array
    {
        return [
            'uuid' => null, 'person_type' => 'pf', 'name' => '', 'document' => '', 'email' => '', 'phone' => '', 'cep' => '',
            'birth_date' => null, 'credit_limit_cents' => 0, 'notes' => '', 'contract_path' => null, 'contract_name' => null,
            'contract_size' => null,
        ];
    }

    /** Dados do layout do admin (titulo, usuario logado, aviso de migrations). */
    private function shell(string $title): array
    {
        return [
            'title' => $title,
            'user' => Auth::user(),
            'pendingCount' => (new InstallState(dirname(__DIR__, 2)))->pendingCount(),
        ];
    }
}
