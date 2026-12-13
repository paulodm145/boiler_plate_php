<?php
/**
 * Tabela generica de uma Grid (o pedaco que o live-grid.js troca com ?partial=1).
 * Recebe $grid (App\Crud\Grid\Grid), $list (App\Http\ListQuery) e $page (App\Database\Page).
 * Toda celula passa por e() (ADR 0004).
 */
$gridColumns = $grid->columnList();
$gridActions = $grid->actionList();
$gridColspan = count($gridColumns) + ($gridActions === [] ? 0 : 1);
?>
<div class="table-responsive admin-table-wrap">
    <table class="table admin-table align-middle mb-0">
        <thead class="admin-table-head">
            <tr>
                <?php foreach ($gridColumns as $column): ?>
                    <?php if ($column->sortExpression() !== null): ?>
                        <?= $list->sortLink($column->label(), $column->key(), $column->alignEnd() ? 'text-end' : '') ?>
                    <?php else: ?>
                        <th<?= $column->alignEnd() ? ' class="text-end"' : '' ?>><?= e($column->label()) ?></th>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($gridActions !== []): ?>
                    <th class="text-end">Ações</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($page->items as $gridRow): ?>
                <tr>
                    <?php foreach ($gridColumns as $column): ?>
                        <td<?= $column->alignEnd() ? ' class="text-end"' : '' ?>>
                            <?php $badgeVariant = $column->badgeVariant($gridRow); ?>
                            <?php if ($badgeVariant !== null): ?>
                                <span class="badge text-bg-<?= e($badgeVariant) ?>"><?= e($column->display($gridRow)) ?></span>
                            <?php else: ?>
                                <?= e($column->display($gridRow)) ?>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <?php if ($gridActions !== []): ?>
                        <td class="text-end admin-actions">
                            <?php foreach ($gridActions as $action): ?>
                                <?php if ($action->kind() === 'delete'): ?>
                                    <form class="d-inline" method="post" action="<?= e($action->url($gridRow)) ?>" data-confirm="<?= e($action->confirm()) ?>" data-confirm-danger>
                                        <?= \App\Core\Csrf::field() ?>
                                        <button class="btn btn-link admin-action-link text-danger p-0 align-baseline" type="submit"><?= e($action->label()) ?></button>
                                    </form>
                                <?php else: ?>
                                    <a class="admin-action-link" href="<?= e($action->url($gridRow)) ?>"><?= e($action->label()) ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if ($page->items === []): ?>
                <tr><td colspan="<?= $gridColspan ?>" class="text-center text-secondary py-4"><?= e($grid->emptyText()) ?></td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php require dirname(__DIR__) . '/admin/partials/pagination.php'; ?>
