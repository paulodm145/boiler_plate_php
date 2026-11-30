<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\ErrorPage;
use App\Core\InstallState;
use App\Core\View;
use App\Database\Page;
use App\Http\Flash;
use App\Http\JsonResponse;
use App\Http\ListQuery;
use App\Http\Redirect;
use App\Http\Requests\DesignSystemClassicRequest;
use App\Http\Requests\DesignSystemExampleRequest;

/**
 * /admin/design-system: vitrine viva dos componentes, so fora de producao
 * (RequireDevelopment). Nada aqui grava dados.
 */
class AdminDesignSystemController
{
    private const SORTABLE = ['name' => 'name', 'city' => 'city', 'amount' => 'amount'];

    public function show(): void
    {
        $list = ListQuery::fromRequest(self::SORTABLE, 'name', 'asc', 10);
        $data = ['page' => $this->samplePage($list), 'list' => $list];

        if ($list->isPartial()) {
            View::render('admin/design-system/table-results', $data);

            return;
        }

        View::render('admin/design-system', $data + [
            'title' => 'Design system | Admin',
            'user' => Auth::user(),
            'pendingCount' => (new InstallState(dirname(__DIR__, 2)))->pendingCount(),
        ]);
    }

    /** Formulario completo: AJAX recebe os dados ja convertidos; sem JS, volta com Flash. */
    public function submitExample(): void
    {
        $data = DesignSystemExampleRequest::validate();

        if (ErrorPage::wantsJson($_SERVER, headers_list())) {
            JsonResponse::send(['message' => 'Dados válidos. Nada foi gravado.', 'data' => $data]);

            return;
        }

        Flash::success('Dados válidos. Nada foi gravado.');
        Redirect::to('/admin/design-system#form-example');
    }

    /** Formulario classico, sem AJAX: erro volta pelo 303 com old(); sucesso com Flash. */
    public function submitClassic(): void
    {
        DesignSystemClassicRequest::validate();

        Flash::success('Formulário clássico válido. Nada foi gravado.');
        Redirect::to('/admin/design-system#form-classic');
    }

    /** Lista ficticia de 30 clientes, filtrada, ordenada e paginada em memoria. */
    private function samplePage(ListQuery $list): Page
    {
        $cities = ['Vitória', 'Vila Velha', 'Serra', 'Cariacica', 'Guarapari', 'Linhares'];
        $rows = [];

        for ($i = 1; $i <= 30; $i++) {
            $rows[] = ['name' => sprintf('Cliente %02d', $i), 'city' => $cities[$i % count($cities)], 'amount' => $i * 137_50];
        }

        if ($list->search() !== '') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => mb_stripos($row['name'] . ' ' . $row['city'], $list->search()) !== false));
        }

        $key = self::SORTABLE[$list->sortKey()];
        usort($rows, static fn (array $a, array $b): int => $list->direction() === 'asc' ? $a[$key] <=> $b[$key] : $b[$key] <=> $a[$key]);

        $page = min($list->page(), Page::pagesFor(count($rows), $list->perPage()));

        return new Page(array_slice($rows, ($page - 1) * $list->perPage(), $list->perPage()), count($rows), $page, $list->perPage());
    }
}
