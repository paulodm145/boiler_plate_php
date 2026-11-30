<?php
/**
 * Resumo dos erros de validacao no topo do formulario. Sempre presente (oculto sem
 * erros) com data-form-errors, para o forms.js preencher depois de um 422 via AJAX.
 */
$formErrorMessages = errors()->flatten();
?>
<div class="alert alert-danger" role="alert" data-form-errors<?= $formErrorMessages === [] ? ' hidden' : '' ?>>
    <p class="fw-semibold mb-1">Corrija os campos destacados:</p>
    <ul class="mb-0">
        <?php foreach ($formErrorMessages as $validationMessage): ?>
            <li><?= e($validationMessage) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
