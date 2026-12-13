<?php

namespace App\Crud\Grid;

use App\Core\View;
use App\Database\Page;
use App\Http\ListQuery;

/**
 * Resposta de uma tela de Grid: a pagina inteira, so a tabela (?partial=1,
 * live-grid.js) ou o arquivo (?export=csv|xlsx|pdf). O Controller so repassa:
 *
 *     $grid = $this->clients->grid();
 *     $list = $grid->listQuery();
 *     GridResponse::send($grid, $list, $this->clients->list($list), $this->shell('Clientes | Admin'));
 */
final class GridResponse
{
    private function __construct()
    {
    }

    /** 'export' | 'partial' | 'page' */
    public static function mode(Grid $grid, ListQuery $list): string
    {
        if ($grid->exportFormat($list) !== null) {
            return 'export';
        }

        return $list->isPartial() ? 'partial' : 'page';
    }

    /** @param array $layout dados do shell do admin (title, user, pendingCount) */
    public static function send(Grid $grid, ListQuery $list, Page $page, array $layout): void
    {
        $data = ['grid' => $grid, 'list' => $list, 'page' => $page];

        switch (self::mode($grid, $list)) {
            case 'export':
                GridExport::build($grid, (string) $grid->exportFormat($list), $page->items)->download((string) $grid->fileName());
                break;
            case 'partial':
                View::render('crud/grid-table', $data);
                break;
            default:
                View::render('crud/index', $data + $layout);
        }
    }
}
