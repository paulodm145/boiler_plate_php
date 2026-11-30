<?php
$colorTokens = [
    '--admin-primary' => 'Primária (links, botões principais, foco)',
    '--admin-primary-dark' => 'Primária escura (hover)',
    '--admin-primary-light' => 'Primária clara (fundos de destaque)',
    '--admin-text' => 'Texto',
    '--admin-muted' => 'Texto secundário',
    '--admin-border' => 'Bordas',
    '--admin-bg' => 'Fundo da página',
    '--admin-surface' => 'Superfícies (cartões, formulários)',
    '--admin-sidebar-bg' => 'Menu lateral',
    '--bs-success' => 'Sucesso',
    '--bs-danger' => 'Erro e ações destrutivas',
    '--bs-warning' => 'Atenção',
    '--bs-info' => 'Informação',
];
?>
<section class="ds-section" id="tokens">
    <h2 class="h4 mb-3">Tokens</h2>
    <p class="text-secondary">Cores do tema (<code>public/assets/css/app.css</code>). Use as variáveis, nunca a cor fixa.</p>
    <div class="ds-swatches mb-4">
        <?php foreach ($colorTokens as $token => $usage): ?>
            <div class="ds-swatch">
                <span class="ds-swatch-color" data-ds-color="<?= e($token) ?>"></span>
                <code><?= e($token) ?></code>
                <small class="text-secondary"><?= e($usage) ?></small>
            </div>
        <?php endforeach; ?>
    </div>
    <h3 class="h6 text-uppercase text-secondary">Tipografia</h3>
    <div class="ds-type mb-3">
        <p class="h3 mb-1">Título da página (h1.h3)</p>
        <p class="h5 mb-1">Título de seção (h2.h5)</p>
        <p class="mb-1">Texto do corpo, com <a href="#tokens">link</a> e <strong>ênfase</strong>.</p>
        <p class="text-secondary small mb-1">Texto secundário (.text-secondary .small): ajudas e legendas.</p>
        <p class="mb-0"><code>código inline</code></p>
    </div>
    <?php $snippet = <<<'HTML'
<h1 class="h3 mb-1">Clientes</h1>
<p class="text-secondary">Texto de apoio.</p>
<div style="color: var(--admin-primary)">...</div>
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
