<?php /** @var \App\Database\Page $page @var \App\Http\ListQuery $list */ ?>
<div class="table-responsive admin-table-wrap">
    <table class="table admin-table align-middle mb-0">
        <thead class="admin-table-head">
            <tr>
                <?= $list->sortLink('Nome', 'name') ?>
                <?= $list->sortLink('Cidade', 'city') ?>
                <?= $list->sortLink('Valor', 'amount', 'text-end') ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($page->items as $row): ?>
                <tr>
                    <td><?= e($row['name']) ?></td>
                    <td><?= e($row['city']) ?></td>
                    <td class="text-end"><?= e(\App\Helpers\MoneyFormat::format($row['amount'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($page->items === []): ?>
                <tr><td colspan="3" class="text-center text-secondary py-4">Nenhum resultado para a busca.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php require dirname(__DIR__) . '/partials/pagination.php'; ?>
