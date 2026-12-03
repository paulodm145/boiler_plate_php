<?php
/**
 * Sidebar do admin. Os itens vem de app/menu.php (App\Http\Menu\Menu): para
 * mudar o menu, mexa la, nao aqui.
 */
$menuBlocks = \App\Http\Menu\Menu::admin()->build((string) ($_SERVER['REQUEST_URI'] ?? '/'));
?>
<div class="offcanvas-lg offcanvas-start admin-sidebar" tabindex="-1" id="adminSidebar" aria-labelledby="adminSidebarLabel">
    <div class="offcanvas-header d-lg-none">
        <h5 class="offcanvas-title" id="adminSidebarLabel">Menu</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#adminSidebar" aria-label="Fechar"></button>
    </div>
    <div class="offcanvas-body d-flex flex-column p-0">
        <a class="admin-brand d-none d-lg-flex" href="/admin">Admin</a>
        <nav class="admin-nav">
            <?php foreach ($menuBlocks as $menuBlock): ?>
                <?php if ($menuBlock['title'] !== null): ?>
                    <div class="admin-nav-section"><?= e($menuBlock['title']) ?></div>
                <?php endif; ?>
                <?php foreach ($menuBlock['items'] as $navItem): ?>
                    <a class="admin-nav-link<?= $navItem['active'] ? ' active' : '' ?>" href="<?= e($navItem['href']) ?>"<?= $navItem['active'] ? ' aria-current="page"' : '' ?>>
                        <span class="admin-nav-label">
                            <?php if ($navItem['icon'] !== null): ?>
                                <?= \App\Core\Icon::svg($navItem['icon'], ['class' => 'admin-nav-icon']) ?>
                            <?php endif; ?>
                            <?= e($navItem['label']) ?>
                        </span>
                        <?php if ($navItem['badge'] !== null): ?>
                            <span class="badge bg-danger rounded-pill"><?= (int) $navItem['badge'] ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
        <div class="admin-sidebar-footer">
            <?php if (($user['email'] ?? '') !== ''): ?>
                <div class="admin-sidebar-user"><?= e($user['email']) ?></div>
            <?php endif; ?>
            <form method="post" action="/admin/logout">
                <?= \App\Core\Csrf::field() ?>
                <button class="btn btn-outline-light btn-sm w-100" type="submit">
                    <?= \App\Core\Icon::svg('arrow-right-from-bracket', ['class' => 'me-1']) ?> Sair
                </button>
            </form>
        </div>
    </div>
</div>
