<?php

declare(strict_types=1);

use App\Core\Middleware\RequireDevelopment;
use App\Http\Menu\Menu;

/*
 * Sidebar do admin (App\Http\Menu\Menu). Um item novo e uma linha aqui; o HTML
 * (app/Views/admin/partials/sidebar.php) nao muda.
 *
 *   $menu->item('Rotulo', '/admin/caminho', 'icone');      icone de App\Core\Icon (ou null)
 *       ->badge(fn () => $contagem)                         numero ao lado; 0/null esconde
 *       ->when(fn () => condicao)                           some quando false
 *       ->activeOn('/admin/outro-caminho');                 acende tambem nestes caminhos
 *   $menu->section('Titulo', function (Menu $menu): void { ... })->when(...);
 *
 * Fica ativo o item de caminho mais longo que casa com a URL (e os filhos dela).
 */
return function (Menu $menu): void {
    $menu->item('Painel', '/admin', 'gauge');
    $menu->item('Clientes', '/admin/clients', 'address-book');
    $menu->item('Usuários', '/admin/users', 'users');
    $menu->item('Configurações', '/admin/settings', 'gear');

    $menu->section('Desenvolvimento', function (Menu $menu): void {
        $menu->item('Design system', '/admin/design-system', 'palette');
    })->when(static fn (): bool => !RequireDevelopment::isProduction());
};
