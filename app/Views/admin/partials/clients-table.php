<?php
/**
 * Tabela de clientes (o pedaco que o live-grid.js troca com ?partial=1).
 * Recebe $page (App\Database\Page) e $list (App\Http\ListQuery).
 */
use App\Helpers\Lgpd;
use App\Helpers\MoneyFormat;
?>
<div class="table-responsive admin-table-wrap">
    <table class="table admin-table align-middle mb-0">
        <thead class="admin-table-head">
            <tr>
                <?= $list->sortLink('Nome', 'name') ?>
                <?= $list->sortLink('CPF/CNPJ', 'document') ?>
                <th>Contato</th>
                <?= $list->sortLink('Limite', 'credit', 'text-end') ?>
                <?= $list->sortLink('Cadastro', 'created') ?>
                <th class="text-end">Ações</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($page->items as $listedClient): ?>
                <tr>
                    <td>
                        <?= e($listedClient['name']) ?>
                        <span class="badge text-bg-<?= $listedClient['person_type'] === 'pj' ? 'info' : 'secondary' ?> ms-1"><?= $listedClient['person_type'] === 'pj' ? 'PJ' : 'PF' ?></span>
                        <?php if ($listedClient['contract_path'] !== null): ?>
                            <a class="small ms-1" href="/admin/clients/<?= e($listedClient['uuid']) ?>/contract" target="_blank" rel="noopener">contrato</a>
                        <?php endif; ?>
                    </td>
                    <td class="text-nowrap"><?= e($listedClient['person_type'] === 'pf' ? Lgpd::cpf($listedClient['document']) : $listedClient['document']) ?></td>
                    <td class="small">
                        <?= e($listedClient['email'] ?? '') ?>
                        <?php if (($listedClient['phone'] ?? null) !== null): ?><br><span class="text-secondary"><?= e($listedClient['phone']) ?></span><?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap"><?= e(MoneyFormat::format((int) $listedClient['credit_limit_cents'])) ?></td>
                    <td><?= e(\App\Helpers\Br\Date::format(substr((string) $listedClient['created_at'], 0, 10))) ?></td>
                    <td class="text-end admin-actions">
                        <a class="admin-action-link" href="/admin/clients/<?= e($listedClient['uuid']) ?>/edit">Editar</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($page->items === []): ?>
                <tr><td colspan="6" class="text-center text-secondary py-4">Nenhum cliente encontrado.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php require __DIR__ . '/pagination.php'; ?>
