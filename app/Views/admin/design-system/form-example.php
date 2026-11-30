<?php
use App\Http\Form;

$required = ' <span class="text-danger">*</span>';
?>
<section class="ds-section" id="form-example">
    <h2 class="h4 mb-1">Formulário completo</h2>
    <p class="text-secondary">
        Todos os tipos de campo, com máscara, calendário, erro em vermelho embaixo de cada campo, resumo no topo e envio por AJAX
        (<code>data-ajax</code>). As regras estão em <code>DesignSystemExampleRequest</code>. <strong>Nada é gravado</strong>: ao enviar
        dados válidos, o painel ao lado mostra o que o Service receberia, já convertido para o banco.
    </p>
    <div class="row g-4">
        <div class="col-xl-8">
            <form id="ds-example-form" method="post" action="/admin/design-system/example#form-example" enctype="multipart/form-data" novalidate data-ajax>
                <?= \App\Core\Csrf::field() ?>
                <?php $formErrorFields = ['name', 'email', 'cpf', 'cnpj', 'cep', 'phone', 'born_on', 'credit', 'weight', 'quantity', 'code', 'plan', 'notes', 'accepted', 'attachment']; ?>
                <?php require dirname(__DIR__) . '/partials/form-errors.php'; ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="ds-name">Nome<?= $required ?></label>
                        <input class="form-control<?= Form::invalid('name') ?>" id="ds-name" name="name" maxlength="120" value="<?= e(old('name')) ?>" required>
                        <?= Form::feedback('name') ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ds-email">E-mail<?= $required ?></label>
                        <input class="form-control<?= Form::invalid('email') ?>" id="ds-email" name="email" type="email" value="<?= e(old('email')) ?>" required>
                        <?= Form::feedback('email') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-cpf">CPF</label>
                        <input class="form-control<?= Form::invalid('cpf') ?>" id="ds-cpf" name="cpf" data-mask="cpf" placeholder="000.000.000-00" value="<?= e(old('cpf')) ?>">
                        <?= Form::feedback('cpf') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-cnpj">CNPJ <span class="text-secondary small">(alfanumérico)</span></label>
                        <input class="form-control<?= Form::invalid('cnpj') ?>" id="ds-cnpj" name="cnpj" data-mask="cnpj" placeholder="12.ABC.345/01DE-35" value="<?= e(old('cnpj')) ?>">
                        <?= Form::feedback('cnpj') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-cep">CEP</label>
                        <input class="form-control<?= Form::invalid('cep') ?>" id="ds-cep" name="cep" data-mask="cep" placeholder="00000-000" value="<?= e(old('cep')) ?>">
                        <?= Form::feedback('cep') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-phone">Telefone</label>
                        <input class="form-control<?= Form::invalid('phone') ?>" id="ds-phone" name="phone" data-mask="phone" placeholder="(00) 00000-0000" value="<?= e(old('phone')) ?>">
                        <?= Form::feedback('phone') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-born-on">Data de nascimento<?= $required ?></label>
                        <input class="form-control<?= Form::invalid('born_on') ?>" id="ds-born-on" name="born_on" data-datepicker data-max="<?= e(gmdate('Y-m-d')) ?>" value="<?= e(old('born_on')) ?>" required>
                        <?= Form::feedback('born_on') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-code">Código <span class="text-secondary small">(máscara própria AA-0000)</span></label>
                        <input class="form-control<?= Form::invalid('code') ?>" id="ds-code" name="code" data-mask="AA-####" placeholder="AB-1234" value="<?= e(old('code')) ?>">
                        <?= Form::feedback('code') ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-credit">Crédito</label>
                        <div class="input-group has-validation">
                            <span class="input-group-text">R$</span>
                            <input class="form-control<?= Form::invalid('credit') ?>" id="ds-credit" name="credit" data-mask="money" placeholder="0,00" value="<?= e(old('credit')) ?>">
                            <?= Form::feedback('credit') ?>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-weight">Peso</label>
                        <div class="input-group has-validation">
                            <input class="form-control<?= Form::invalid('weight') ?>" id="ds-weight" name="weight" data-mask="weight" placeholder="0,000" value="<?= e(old('weight')) ?>">
                            <span class="input-group-text">kg</span>
                            <?= Form::feedback('weight') ?>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ds-quantity">Quantidade</label>
                        <input class="form-control<?= Form::invalid('quantity') ?>" id="ds-quantity" name="quantity" data-mask="integer" placeholder="0" value="<?= e(old('quantity')) ?>">
                        <?= Form::feedback('quantity') ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ds-plan">Plano<?= $required ?></label>
                        <?php $plan = old('plan', ''); ?>
                        <select class="form-select<?= Form::invalid('plan') ?>" id="ds-plan" name="plan" required>
                            <option value="">Selecione...</option>
                            <?php foreach (['basic' => 'Básico', 'pro' => 'Profissional', 'enterprise' => 'Empresarial'] as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $plan === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= Form::feedback('plan') ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ds-attachment">Anexo <span class="text-secondary small">(PDF, JPG ou PNG até 2 MB; tipo conferido pelo conteúdo)</span></label>
                        <input class="form-control<?= Form::invalid('attachment') ?>" id="ds-attachment" name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png">
                        <?= Form::feedback('attachment') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="ds-notes">Observações</label>
                        <textarea class="form-control<?= Form::invalid('notes') ?>" id="ds-notes" name="notes" rows="3" maxlength="500"><?= e(old('notes')) ?></textarea>
                        <?= Form::feedback('notes') ?>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input<?= Form::invalid('accepted') ?>" id="ds-accepted" name="accepted" type="checkbox" value="1" <?= old('accepted') ? 'checked' : '' ?>>
                            <label class="form-check-label" for="ds-accepted">Li e aceito os termos<?= $required ?></label>
                            <?= Form::feedback('accepted') ?>
                        </div>
                    </div>
                </div>
                <div class="d-flex justify-content-end gap-2 mt-4">
                    <button type="reset" class="btn btn-outline-secondary">Limpar</button>
                    <button type="submit" class="btn btn-primary">Validar</button>
                </div>
            </form>
        </div>
        <div class="col-xl-4">
            <div class="ds-converted">
                <p class="fw-semibold mb-1">O que o Service receberia</p>
                <p class="text-secondary small">Depois de <code>validate()</code> + <code>transform()</code>: data ISO, dinheiro em centavos, peso decimal.</p>
                <pre data-ds-converted>Envie o formulário com dados válidos.</pre>
            </div>
        </div>
    </div>
    <?php $snippet = <<<'HTML'
<form method="post" action="/admin/clients" novalidate data-ajax>
    <?= \App\Core\Csrf::field() ?>
    <?php require __DIR__ . '/partials/form-errors.php'; ?>   <!-- resumo, DENTRO do form -->

    <label class="form-label" for="cnpj">CNPJ <span class="text-danger">*</span></label>
    <input class="form-control<?= Form::invalid('cnpj') ?>" id="cnpj" name="cnpj" data-mask="cnpj"
        value="<?= e(old('cnpj', $client['cnpj'])) ?>">
    <?= Form::feedback('cnpj') ?>

    <input class="form-control<?= Form::invalid('born_on') ?>" name="born_on" data-datepicker
        value="<?= e(old('born_on', \App\Helpers\Br\Date::format($client['born_on']))) ?>">
    <?= Form::feedback('born_on') ?>

    <!-- O "R$" fica no input-group: no valor vai so o numero BR ("1.234,56"), que Input::money le. -->
    <?php $credit = $client['credit_cents'] === null ? '' : \App\Helpers\Number::format($client['credit_cents'] / 100, 2); ?>
    <div class="input-group has-validation">
        <span class="input-group-text">R$</span>
        <input class="form-control<?= Form::invalid('credit') ?>" name="credit" data-mask="money"
            value="<?= e(old('credit', $credit)) ?>">
        <?= Form::feedback('credit') ?>
    </div>
</form>

// FormRequest
public function rules(): array
{
    return ['cnpj' => 'required|cnpj', 'born_on' => 'required|date_br', 'credit' => 'nullable|money'];
}

protected function transform(array $data): array
{
    $data['born_on'] = Br\Date::parse($data['born_on']);
    $data['credit_cents'] = Input::money($data['credit'] ?? '');
    return $data;
}

// Controller: $this->clients->create(StoreClientRequest::validate()); Flash::success(...); Redirect::to(...);
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
