<section class="ds-section" id="table">
    <h2 class="h4 mb-1">Listagem</h2>
    <p class="text-secondary">Busca, ordenação, "exibir N" e paginação no servidor (<code>ListQuery</code> + <code>Page</code>), com troca ao vivo pelo <code>live-grid.js</code>. Os dados são fictícios.</p>
    <div data-live-grid>
        <form class="row g-2 align-items-end mb-3" method="get" action="/admin/design-system" data-grid-filters>
            <div class="col-md-6">
                <label class="form-label small mb-1" for="ds-q">Buscar</label>
                <input class="form-control" id="ds-q" name="q" type="search" value="<?= e($list->search()) ?>" placeholder="Nome ou cidade">
            </div>
            <div class="col-6 col-md-3">
                <?php require dirname(__DIR__) . '/partials/page-size.php'; ?>
            </div>
            <div class="col-6 col-md-3">
                <button class="btn btn-outline-secondary w-100" type="submit">Filtrar</button>
            </div>
        </form>
        <div data-grid-results>
            <?php require __DIR__ . '/table-results.php'; ?>
        </div>
    </div>
    <?php $snippet = <<<'HTML'
// Repository: Paginator::sql($db, $sql, $params, $list, 'id ASC') ou Model::query()->paginate($list)
// Controller:
$list = ListQuery::fromRequest(ClientRepository::SORTABLE, 'name');
$data = ['page' => $this->clients->list($list), 'list' => $list];
$list->isPartial() ? View::render('admin/partials/clients-table', $data) : View::render('admin/clients', $data + ...);

// View: <div data-live-grid> <form data-grid-filters method="get">...</form> <div data-grid-results>...</div> </div>
// Tabela: <?= $list->sortLink('Nome', 'name') ?> ... <?php require __DIR__ . '/partials/pagination.php'; ?>
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
