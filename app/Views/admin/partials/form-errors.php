<?php
/**
 * Resumo dos erros de validacao no topo do formulario (coloque DENTRO do <form>).
 * Sempre presente (oculto sem erros) com data-form-errors, para o forms.js preencher
 * depois de um 422 via AJAX. $formErrorFields (opcional): so os erros desses campos,
 * quando a pagina tem mais de um formulario.
 */
$formErrorBag = errors()->all();

if (isset($formErrorFields)) {
    $formErrorBag = array_intersect_key($formErrorBag, array_flip($formErrorFields));
}

$formErrorMessages = array_merge([], ...array_values($formErrorBag));
?>
<div class="alert alert-danger" role="alert" data-form-errors<?= $formErrorMessages === [] ? ' hidden' : '' ?>>
    <p class="fw-semibold mb-1">Corrija os campos destacados:</p>
    <ul class="mb-0">
        <?php foreach ($formErrorMessages as $validationMessage): ?>
            <li><?= e($validationMessage) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php unset($formErrorFields); ?>
