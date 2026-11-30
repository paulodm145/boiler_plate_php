<?php use App\Http\Form; ?>
<section class="ds-section" id="form-classic">
    <h2 class="h4 mb-1">Formulário clássico (sem AJAX)</h2>
    <p class="text-secondary">
        Sem <code>data-ajax</code>, o envio recarrega a página. Com erro, o servidor volta para cá (303) com as mensagens e o que foi
        digitado (<code>old()</code>). É assim também que qualquer formulário funciona com o JavaScript desligado.
    </p>
    <form method="post" action="/admin/design-system/classic#form-classic" novalidate class="ds-narrow">
        <?= \App\Core\Csrf::field() ?>
        <?php $formErrorFields = ['classic_name', 'classic_date']; ?>
        <?php require dirname(__DIR__) . '/partials/form-errors.php'; ?>
        <div class="mb-3">
            <label class="form-label" for="ds-classic-name">Nome <span class="text-danger">*</span></label>
            <input class="form-control<?= Form::invalid('classic_name') ?>" id="ds-classic-name" name="classic_name" maxlength="60" value="<?= e(old('classic_name')) ?>">
            <?= Form::feedback('classic_name') ?>
        </div>
        <div class="mb-3">
            <label class="form-label" for="ds-classic-date">Data <span class="text-danger">*</span></label>
            <input class="form-control<?= Form::invalid('classic_date') ?>" id="ds-classic-date" name="classic_date" data-datepicker value="<?= e(old('classic_date')) ?>">
            <?= Form::feedback('classic_date') ?>
        </div>
        <button type="submit" class="btn btn-primary">Enviar sem AJAX</button>
    </form>
    <?php $snippet = <<<'HTML'
<form method="post" action="/admin/clients" novalidate>   <!-- sem data-ajax -->
    <?= \App\Core\Csrf::field() ?>
    <?php require __DIR__ . '/partials/form-errors.php'; ?>
    ...
</form>
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
