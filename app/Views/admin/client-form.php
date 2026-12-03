<?php
use App\Helpers\Br\Date;
use App\Helpers\Number;
use App\Http\Form;

$isCompany = old('person_type', $client['person_type']) === 'pj';
$action = $isNew ? '/admin/clients' : '/admin/clients/' . $client['uuid'] . '/edit';
$creditValue = (int) $client['credit_limit_cents'] > 0 ? Number::format(intdiv((int) $client['credit_limit_cents'], 100)) . ',' . str_pad((string) ((int) $client['credit_limit_cents'] % 100), 2, '0', STR_PAD_LEFT) : '';
require __DIR__ . '/partials/shell-top.php';
?>
            <h1 class="h3 mb-4"><?= $isNew ? 'Novo cliente' : 'Editar cliente' ?></h1>
            <form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" novalidate data-ajax data-client-form>
                <?= \App\Core\Csrf::field() ?>
                <?php require __DIR__ . '/partials/form-errors.php'; ?>

                <div class="content-surface p-3 p-md-4 mb-3">
                    <h2 class="h6 mb-3">Identificação</h2>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="person_type">Tipo de pessoa <span class="text-danger">*</span></label>
                            <select class="form-select<?= Form::invalid('person_type') ?>" id="person_type" name="person_type" required data-client-type>
                                <option value="pf" <?= !$isCompany ? 'selected' : '' ?>>Pessoa física</option>
                                <option value="pj" <?= $isCompany ? 'selected' : '' ?>>Pessoa jurídica</option>
                            </select>
                            <?= Form::feedback('person_type') ?>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="name"><span data-client-label data-pf="Nome" data-pj="Razão social">Nome / razão social</span> <span class="text-danger">*</span></label>
                            <input class="form-control<?= Form::invalid('name') ?>" id="name" name="name" maxlength="160"
                                value="<?= e(old('name', $client['name'])) ?>" required>
                            <?= Form::feedback('name') ?>
                        </div>
                        <div class="col-md-4" data-client-only="pf">
                            <label class="form-label" for="cpf">CPF <span class="text-danger">*</span></label>
                            <input class="form-control<?= Form::invalid('cpf') ?>" id="cpf" name="cpf" data-mask="cpf" placeholder="000.000.000-00"
                                value="<?= e(old('cpf', $isCompany ? '' : $client['document'])) ?>">
                            <?= Form::feedback('cpf') ?>
                        </div>
                        <div class="col-md-4" data-client-only="pj">
                            <label class="form-label" for="cnpj">CNPJ <span class="text-danger">*</span></label>
                            <input class="form-control<?= Form::invalid('cnpj') ?>" id="cnpj" name="cnpj" data-mask="cnpj" placeholder="12.ABC.345/01DE-35"
                                value="<?= e(old('cnpj', $isCompany ? $client['document'] : '')) ?>">
                            <?= Form::feedback('cnpj') ?>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="birth_date"><span data-client-label data-pf="Data de nascimento" data-pj="Data de fundação">Data de nascimento / fundação</span></label>
                            <input class="form-control<?= Form::invalid('birth_date') ?>" id="birth_date" name="birth_date" data-datepicker data-max="<?= e(gmdate('Y-m-d')) ?>"
                                value="<?= e(old('birth_date', Date::format($client['birth_date']))) ?>">
                            <?= Form::feedback('birth_date') ?>
                        </div>
                    </div>
                </div>

                <div class="content-surface p-3 p-md-4 mb-3">
                    <h2 class="h6 mb-3">Contato e crédito</h2>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="email">E-mail <span class="text-secondary small">(recebe as boas-vindas pela fila)</span></label>
                            <input class="form-control<?= Form::invalid('email') ?>" id="email" name="email" type="email" maxlength="180"
                                value="<?= e(old('email', $client['email'])) ?>">
                            <?= Form::feedback('email') ?>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="phone">Telefone</label>
                            <input class="form-control<?= Form::invalid('phone') ?>" id="phone" name="phone" data-mask="phone" placeholder="(00) 00000-0000"
                                value="<?= e(old('phone', $client['phone'])) ?>">
                            <?= Form::feedback('phone') ?>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="cep">CEP</label>
                            <input class="form-control<?= Form::invalid('cep') ?>" id="cep" name="cep" data-mask="cep" placeholder="00000-000"
                                value="<?= e(old('cep', $client['cep'])) ?>">
                            <?= Form::feedback('cep') ?>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="credit_limit">Limite de crédito</label>
                            <div class="input-group has-validation">
                                <span class="input-group-text">R$</span>
                                <input class="form-control<?= Form::invalid('credit_limit') ?>" id="credit_limit" name="credit_limit" data-mask="money" placeholder="0,00"
                                    value="<?= e(old('credit_limit', $creditValue)) ?>">
                                <?= Form::feedback('credit_limit') ?>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="notes">Observações <span class="text-secondary small">(entram na busca)</span></label>
                            <textarea class="form-control<?= Form::invalid('notes') ?>" id="notes" name="notes" rows="3" maxlength="2000"><?= e(old('notes', $client['notes'])) ?></textarea>
                            <?= Form::feedback('notes') ?>
                        </div>
                    </div>
                </div>

                <div class="content-surface p-3 p-md-4 mb-4">
                    <h2 class="h6 mb-3">Contrato</h2>
                    <?php if (!$isNew && $client['contract_path'] !== null): ?>
                        <p class="mb-2">
                            Atual: <a href="/admin/clients/<?= e($client['uuid']) ?>/contract" target="_blank" rel="noopener"><?= e($client['contract_name']) ?></a>
                            <span class="text-secondary small">(<?= e(Number::fileSize((int) $client['contract_size'])) ?>, disco <?= e($client['contract_disk']) ?>)</span>
                        </p>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="remove_contract" name="remove_contract" value="1" <?= old('remove_contract') === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="remove_contract">Remover o contrato atual</label>
                        </div>
                    <?php endif; ?>
                    <label class="form-label" for="contract"><?= !$isNew && $client['contract_path'] !== null ? 'Trocar por outro' : 'Arquivo' ?> <span class="text-secondary small">(PDF, JPG ou PNG até 5 MB; tipo conferido pelo conteúdo)</span></label>
                    <input class="form-control<?= Form::invalid('contract') ?>" id="contract" name="contract" type="file" accept=".pdf,.jpg,.jpeg,.png">
                    <?= Form::feedback('contract') ?>
                </div>

                <div class="d-flex justify-content-between">
                    <div>
                        <?php if (!$isNew): ?>
                            <button class="btn btn-outline-danger" type="submit" form="delete-client-form">Excluir</button>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex gap-2">
                        <a class="btn btn-outline-secondary" href="/admin/clients">Cancelar</a>
                        <button class="btn btn-primary" type="submit">Salvar</button>
                    </div>
                </div>
            </form>
            <?php if (!$isNew): ?>
                <form id="delete-client-form" method="post" action="/admin/clients/<?= e($client['uuid']) ?>/delete" data-confirm="Excluir este cliente e o contrato dele? Esta ação não pode ser desfeita." data-confirm-danger><?= \App\Core\Csrf::field() ?></form>
            <?php endif; ?>
<?php $extraScripts = ['js/clients.js']; ?>
<?php require __DIR__ . '/partials/shell-bottom.php'; ?>
</body>
</html>
