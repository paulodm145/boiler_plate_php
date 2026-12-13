<?php

namespace App\Crud\Grid;

use App\Helpers\Export\CsvExport;
use App\Helpers\Export\Export;
use App\Helpers\Export\PdfExport;
use App\Helpers\Export\XlsxExport;
use App\Helpers\LocalTime;
use InvalidArgumentException;

/**
 * Arquivo exportado de uma Grid: as colunas declaradas viram cabecalho e linhas
 * de CsvExport, XlsxExport ou PdfExport (protecao contra formula sempre ligada).
 * CSV e PDF levam o texto da tela; o XLSX leva numeros e datas como valores,
 * para a planilha somar e ordenar.
 */
final class GridExport
{
    private const XLSX_TYPES = ['money' => 'money', 'date' => 'date', 'datetime' => 'date', 'number' => 'integer', 'decimal' => 'decimal'];

    private const LANDSCAPE_FROM = 6;

    private function __construct()
    {
    }

    public static function build(Grid $grid, string $format, array $rows): Export
    {
        $header = array_map(static fn (Column $column): string => $column->label(), $grid->columnList());

        return match ($format) {
            'csv' => new CsvExport($header, self::textRows($grid, $rows)),
            'xlsx' => (new XlsxExport($header, self::xlsxRows($grid, $rows)))->types(self::xlsxTypes($grid)),
            'pdf' => self::pdf($grid, $header, $rows),
            default => throw new InvalidArgumentException('GridExport: formato desconhecido ' . $format),
        };
    }

    /** Linhas como a tela mostra (texto formatado). */
    public static function textRows(Grid $grid, array $rows): array
    {
        return array_map(
            static fn (array $row): array => array_map(static fn (Column $column): string => $column->display($row), $grid->columnList()),
            array_values($rows)
        );
    }

    /** Linhas do XLSX: dinheiro em reais, datas Y-m-d (hora local), numeros como numeros. */
    public static function xlsxRows(Grid $grid, array $rows): array
    {
        return array_map(static function (array $row) use ($grid): array {
            return array_map(static function (Column $column) use ($row): mixed {
                $raw = $column->raw($row);

                if ($raw === null || $raw === '' || !isset(self::XLSX_TYPES[$column->type()])) {
                    return $raw === null || $raw === '' ? null : $column->display($row);
                }

                return match ($column->type()) {
                    'money' => (int) $raw / 100,
                    'number' => (int) $raw,
                    'decimal' => (string) $raw,
                    'datetime' => LocalTime::fromUtc((string) $raw, 'Y-m-d H:i:s'),
                    default => (string) $raw,
                };
            }, $grid->columnList());
        }, array_values($rows));
    }

    /** @return array<int, string> indice da coluna => tipo do XlsxExport */
    public static function xlsxTypes(Grid $grid): array
    {
        $types = [];

        foreach ($grid->columnList() as $index => $column) {
            if (isset(self::XLSX_TYPES[$column->type()])) {
                $types[$index] = self::XLSX_TYPES[$column->type()];
            }
        }

        return $types;
    }

    private static function pdf(Grid $grid, array $header, array $rows): PdfExport
    {
        $pdf = (new PdfExport($header, self::textRows($grid, $rows)))->title($grid->heading() !== '' ? $grid->heading() : (string) $grid->fileName());
        $right = array_keys(array_filter($grid->columnList(), static fn (Column $column): bool => $column->alignEnd()));

        if ($right !== []) {
            $pdf->alignRight($right);
        }

        return count($header) >= self::LANDSCAPE_FROM ? $pdf->landscape() : $pdf;
    }
}
