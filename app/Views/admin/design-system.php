<?php
/**
 * Design system: vitrine viva do boilerplate (so fora de producao). Cada secao e uma
 * partial em admin/design-system/ com o exemplo e o trecho "Como usar" juntos.
 *
 * @var \App\Database\Page $page
 * @var \App\Http\ListQuery $list
 */
$sections = [
    'tokens' => 'Tokens',
    'buttons' => 'Botões',
    'alerts' => 'Alertas e estados',
    'form-example' => 'Formulário completo',
    'form-classic' => 'Formulário clássico',
    'feedback' => 'Diálogos e toasts',
    'table' => 'Listagem',
];

require __DIR__ . '/partials/shell-top.php';
?>
            <div class="mb-4">
                <h1 class="h3 mb-1">Design system</h1>
                <p class="text-secondary mb-0">
                    Tudo o que o boilerplate oferece para montar telas, funcionando. Copie daqui ao criar um formulário ou uma lista.
                    Disponível só fora de produção. Guias: <code>docs/componentes-js.md</code> e o CLAUDE.md.
                </p>
            </div>
            <div class="row g-4">
                <div class="col-lg-2">
                    <?php require __DIR__ . '/design-system/nav.php'; ?>
                </div>
                <div class="col-lg-10">
                    <?php foreach (array_keys($sections) as $section): ?>
                        <?php require __DIR__ . '/design-system/' . $section . '.php'; ?>
                    <?php endforeach; ?>
                </div>
            </div>
<?php $extraScripts = ['js/live-grid.js', 'js/design-system.js']; ?>
<?php require __DIR__ . '/partials/shell-bottom.php'; ?>
</body>
</html>
