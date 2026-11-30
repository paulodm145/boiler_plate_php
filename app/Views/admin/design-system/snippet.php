<?php
/**
 * Bloco "Como usar": $snippet (texto, mostrado escapado) com botao de copiar.
 * Uso: <?php $snippet = <<<'HTML' ... HTML; require __DIR__ . '/snippet.php'; ?>
 */
?>
<details class="ds-snippet">
    <summary>Como usar</summary>
    <div class="ds-snippet-body">
        <button type="button" class="btn btn-sm btn-outline-secondary ds-copy" data-ds-copy>Copiar</button>
        <pre><code><?= e(trim($snippet)) ?></code></pre>
    </div>
</details>
<?php unset($snippet); ?>
