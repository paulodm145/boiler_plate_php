<?php use App\Core\Icon; ?>
<section class="ds-section" id="buttons">
    <h2 class="h4 mb-3">Botões</h2>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-primary">Salvar</button>
        <button type="button" class="btn btn-outline-secondary">Cancelar</button>
        <button type="button" class="btn btn-outline-primary">Secundário</button>
        <button type="button" class="btn btn-danger">Excluir</button>
        <button type="button" class="btn btn-outline-danger">Excluir (contorno)</button>
        <button type="button" class="btn btn-link">Link</button>
        <button type="button" class="btn btn-primary" disabled>Desabilitado</button>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <button type="button" class="btn btn-primary btn-sm">Pequeno</button>
        <button type="button" class="btn btn-primary">Normal</button>
        <button type="button" class="btn btn-primary btn-lg">Grande</button>
        <button type="button" class="btn btn-outline-secondary"><?= Icon::svg('plus', ['class' => 'me-1']) ?> Com ícone</button>
    </div>
    <p class="text-secondary small">Uma ação primária por tela. Ação destrutiva sempre com <code>data-confirm</code> (veja Diálogos).</p>
    <?php $snippet = <<<'HTML'
<button type="submit" class="btn btn-primary">Salvar</button>
<a class="btn btn-outline-secondary" href="/admin/clients">Cancelar</a>
<button type="button" class="btn btn-outline-secondary"><?= \App\Core\Icon::svg('plus', ['class' => 'me-1']) ?> Novo</button>
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
