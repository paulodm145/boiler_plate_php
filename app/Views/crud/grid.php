<?php
/**
 * Listagem generica: filtros (GET, funciona sem JS), exportacao e a tabela.
 * Recebe $grid (App\Crud\Grid\Grid), $list (App\Http\ListQuery) e $page (App\Database\Page).
 */
$gridPath = $grid->basePath();
?>
<div data-live-grid>
    <form class="row g-2 align-items-end mb-3" method="get" action="<?= e($gridPath) ?>" data-grid-filters>
        <?php if ($grid->searchColumns() !== []): ?>
            <div class="col-md-4">
                <label class="form-label small mb-1" for="grid-q">Buscar</label>
                <input class="form-control" id="grid-q" name="q" type="search" value="<?= e($list->search()) ?>">
            </div>
        <?php endif; ?>
        <?php foreach ($grid->filterList() as $filter): ?>
            <?php if ($filter->type() === 'dateRange'): ?>
                <?php foreach (['from' => 'de', 'to' => 'até'] as $suffix => $word): ?>
                    <?php $param = $filter->key() . '_' . $suffix; ?>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1" for="grid-<?= e($param) ?>"><?= e($filter->label()) ?> (<?= e($word) ?>)</label>
                        <input class="form-control" id="grid-<?= e($param) ?>" name="<?= e($param) ?>" data-datepicker data-mask="date" value="<?= e($filter->inputValue($list, $param)) ?>" placeholder="dd/mm/aaaa">
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <?php $current = $filter->value($list); ?>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1" for="grid-<?= e($filter->key()) ?>"><?= e($filter->label()) ?></label>
                    <select class="form-select" id="grid-<?= e($filter->key()) ?>" name="<?= e($filter->key()) ?>">
                        <option value="">Todos</option>
                        <?php foreach ($filter->options() as $value => $text): ?>
                            <option value="<?= e((string) $value) ?>"<?= $current === (string) $value ? ' selected' : '' ?>><?= e($text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="col-6 col-md-2">
            <?php require dirname(__DIR__) . '/admin/partials/page-size.php'; ?>
        </div>
        <div class="col-6 col-md-2">
            <button class="btn btn-outline-secondary w-100" type="submit">Filtrar</button>
        </div>
    </form>
    <?php if ($grid->fileName() !== null): ?>
        <p class="small text-secondary mb-2">
            Exportar:
            <a href="<?= e($list->url(['export' => 'csv', 'page' => null], $gridPath)) ?>" data-grid-export>CSV</a> ·
            <a href="<?= e($list->url(['export' => 'xlsx', 'page' => null], $gridPath)) ?>" data-grid-export>Excel</a> ·
            <a href="<?= e($list->url(['export' => 'pdf', 'page' => null], $gridPath)) ?>" data-grid-export>PDF</a>
        </p>
    <?php endif; ?>
    <div data-grid-results>
        <?php require __DIR__ . '/grid-table.php'; ?>
    </div>
</div>
