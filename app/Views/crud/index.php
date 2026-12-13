<?php
/**
 * Pagina de listagem de uma Grid (GridResponse::send). Recebe $grid, $list, $page
 * e os dados do shell do admin ($title, $user, $pendingCount).
 */
require dirname(__DIR__) . '/admin/partials/shell-top.php';
?>
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h1 class="h3 mb-0"><?= e($grid->heading()) ?></h1>
                <?php if ($grid->createUrl() !== null): ?>
                    <a class="btn btn-primary" href="<?= e($grid->createUrl()) ?>"><?= e($grid->createLabel()) ?></a>
                <?php endif; ?>
            </div>
            <?php require __DIR__ . '/grid.php'; ?>
<?php $extraScripts = ['js/live-grid.js']; ?>
<?php require dirname(__DIR__) . '/admin/partials/shell-bottom.php'; ?>
</body>
</html>
