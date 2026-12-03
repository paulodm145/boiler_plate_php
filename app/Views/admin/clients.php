<?php
use App\Helpers\MoneyFormat;

$exportQuery = static fn (string $format): string => '/admin/clients/export/' . $format
    . (($q = array_filter(['q' => $list->search(), 'type' => $type], static fn ($v) => $v !== '')) !== [] ? '?' . http_build_query($q) : '');

require __DIR__ . '/partials/shell-top.php';
?>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                <h1 class="h3 mb-0">Clientes</h1>
                <div class="d-flex flex-wrap gap-2">
                    <div class="btn-group" role="group" aria-label="Exportar" data-client-export>
                        <a class="btn btn-outline-secondary" href="<?= e($exportQuery('csv')) ?>" data-format="csv">CSV</a>
                        <a class="btn btn-outline-secondary" href="<?= e($exportQuery('xlsx')) ?>" data-format="xlsx">Excel</a>
                        <a class="btn btn-outline-secondary" href="<?= e($exportQuery('pdf')) ?>" data-format="pdf">PDF</a>
                    </div>
                    <a class="btn btn-primary" href="/admin/clients/create"><?= \App\Core\Icon::svg('plus', ['class' => 'me-1']) ?> Novo cliente</a>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="dash-stat"><span class="dash-stat-value"><?= (int) $totals['total'] ?></span><span class="dash-stat-label">Clientes</span></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="dash-stat"><span class="dash-stat-value"><?= (int) $totals['people'] ?></span><span class="dash-stat-label">Pessoas físicas</span></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="dash-stat"><span class="dash-stat-value"><?= (int) $totals['companies'] ?></span><span class="dash-stat-label">Pessoas jurídicas</span></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="dash-stat"><span class="dash-stat-value fs-5"><?= e(MoneyFormat::format((int) $totals['credit_cents'])) ?></span><span class="dash-stat-label">Crédito concedido (cache de 10 min)</span></div>
                </div>
            </div>

            <div data-live-grid>
                <form class="row g-2 align-items-end mb-3" method="get" action="/admin/clients" data-grid-filters>
                    <div class="col-md-5">
                        <label class="form-label small mb-1" for="q">Buscar</label>
                        <input class="form-control" id="q" name="q" type="search" value="<?= e($list->search()) ?>" placeholder="Nome, e-mail, observações ou CPF/CNPJ">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="type">Tipo</label>
                        <select class="form-select" id="type" name="type">
                            <option value="">Todos</option>
                            <option value="pf" <?= $type === 'pf' ? 'selected' : '' ?>>Pessoa física</option>
                            <option value="pj" <?= $type === 'pj' ? 'selected' : '' ?>>Pessoa jurídica</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <?php require __DIR__ . '/partials/page-size.php'; ?>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-secondary w-100" type="submit">Filtrar</button>
                    </div>
                </form>
                <div data-grid-results>
                    <?php require __DIR__ . '/partials/clients-table.php'; ?>
                </div>
            </div>
<?php $extraScripts = ['js/live-grid.js', 'js/clients.js']; ?>
<?php require __DIR__ . '/partials/shell-bottom.php'; ?>
</body>
</html>
