<section class="ds-section" id="feedback">
    <h2 class="h4 mb-3">Diálogos e toasts</h2>
    <p class="text-secondary">Nunca <code>alert()</code>/<code>confirm()</code> nativos nem <code>onclick=</code> (o CSP bloqueia).</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-outline-success" data-ds-toast="success">Toast de sucesso</button>
        <button type="button" class="btn btn-outline-danger" data-ds-toast="error">Toast de erro</button>
        <button type="button" class="btn btn-outline-warning" data-ds-toast="warning">Toast de atenção</button>
        <button type="button" class="btn btn-outline-info" data-ds-toast="info">Toast de informação</button>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-outline-secondary" data-ds-dialog="alert">Alerta</button>
        <button type="button" class="btn btn-outline-secondary" data-ds-dialog="confirm">Confirmação</button>
        <button type="button" class="btn btn-outline-danger" data-ds-dialog="danger">Confirmação de perigo</button>
        <a class="btn btn-link" href="#feedback" data-confirm="Ir para o topo desta seção?" data-confirm-button="Ir">Link com data-confirm</a>
    </div>
    <?php $snippet = <<<'HTML'
App.toast.success('Cliente salvo.');
App.toast.error('Não foi possível salvar.');   // fica até ser fechado

App.dialog.alert('Exportação concluída.');
App.dialog.confirm('Arquivar este cliente?', { confirmText: 'Arquivar' }).then(function (ok) { ... });

<form method="post" action="/admin/clients/abc" data-confirm="Excluir este cliente?" data-confirm-danger>
    <?= \App\Core\Csrf::field() ?>
    <input type="hidden" name="_method" value="DELETE">
    <button class="btn btn-outline-danger">Excluir</button>
</form>
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
