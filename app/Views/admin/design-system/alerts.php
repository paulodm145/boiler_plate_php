<section class="ds-section" id="alerts">
    <h2 class="h4 mb-3">Alertas e estados</h2>
    <div class="alert alert-success">Cliente salvo. (<code>Flash::success()</code>)</div>
    <div class="alert alert-danger">Não foi possível salvar. (<code>Flash::error()</code>)</div>
    <div class="alert alert-warning">Há 2 migrations pendentes.</div>
    <div class="alert alert-info">O SMTP está definido no arquivo <code>.env</code>.</div>
    <div class="alert alert-danger" role="alert">
        <p class="fw-semibold mb-1">Corrija os campos destacados:</p>
        <ul class="mb-0">
            <li>O campo nome é obrigatório.</li>
            <li>Informe um CNPJ válido.</li>
        </ul>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <span class="badge text-bg-primary">Novo</span>
        <span class="badge text-bg-success">Ativo</span>
        <span class="badge text-bg-secondary">Arquivado</span>
        <span class="badge text-bg-danger">Atrasado</span>
        <span class="badge text-bg-info">.env</span>
    </div>
    <div class="ds-empty mb-3">
        <p class="fw-semibold mb-1">Nenhum cliente ainda</p>
        <p class="text-secondary small mb-2">Quando houver clientes, eles aparecem aqui.</p>
        <button type="button" class="btn btn-sm btn-primary">Cadastrar o primeiro</button>
    </div>
    <?php $snippet = <<<'HTML'
// Controller, depois de salvar:
Flash::success('Cliente salvo.');
Redirect::to('/admin/clients');

// O shell do admin (shell-top.php) mostra o Flash sozinho.
// O resumo de erros vem de partials/form-errors.php, DENTRO do <form>.
HTML; require __DIR__ . '/snippet.php'; ?>
</section>
