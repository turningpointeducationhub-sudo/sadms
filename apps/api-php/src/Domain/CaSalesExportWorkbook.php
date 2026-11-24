<?php declare(strict_types=1);

namespace App\Domain;

// Same scoped Composer load as OrderExportController — only requests that build this workbook pay for it.
require_once __DIR__ . '/../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Style\Style;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The CA / Tally import workbook in the CA's SALES IMPORT layout: one worksheet, row 1 = the profile's 44 headers in
 * template order (the 9 unnamed columns AJ..AR have a styled header cell with no value), row 2 onward = one row per
 * invoice line, every column A..AR present on every row. Widths, row heights, fonts, borders, alignment and print setup
 * come from CaSalesExportProfile::TEMPLATE_*. Nothing else — no sample data, separator row, column-number row, totals
 * footer or spare rows. Validation messages and batch metadata stay in the application, never in this sheet.
 *
 * Cell types are explicit: names, addresses, GSTIN, invoice number, unit and the invoice date are TEXT cells;
 * amounts, rates and quantities are NUMERIC cells in "General" format, as in the sheet; PIN, GST state code and HSN
 * are numeric when that keeps every digit, otherwise text. A missing value is a styled cell with NO value (the
 * sheet's own blank cells are styled the same way). No value is ever written as a formula — text that starts with
 * = + - @ is stored as a literal string and additionally carries Excel's quote-prefix flag.
 */
final class CaSalesExportWorkbook
{
    /**
     * @param list<array{key:string,header:string,type:string}> $columns
     * @param list<array{cells:array<string,?string>}> $rows
     */
    public static function build(array $columns, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setCreator('SADMS')->setTitle('')->setDescription('');
        [$sheetFont, $sheetSize] = CaSalesExportProfile::TEMPLATE_FONTS['sheet'];
        $spreadsheet->getDefaultStyle()->applyFromArray(['font' => ['name' => $sheetFont, 'size' => $sheetSize],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true]]);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(CaSalesExportProfile::SHEET_NAME);
        $sheet->setShowGridlines(false);
        $sheet->freezePane('B2'); // the header row and column A stay in view
        $page = CaSalesExportProfile::TEMPLATE_PAGE;
        $m = $page['margins'];
        $sheet->getPageMargins()->setLeft($m['left'])->setRight($m['right'])->setTop($m['top'])->setBottom($m['bottom'])->setHeader($m['header'])->setFooter($m['footer']);
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setScale($page['scale']);
        $sheet->getHeaderFooter()->setOddFooter($page['footer']);
        $sheet->getDefaultRowDimension()->setRowHeight($page['default_row_height']);
        $sheet->getDefaultColumnDimension()->setWidth($page['default_col_width']);

        $xf = self::styles($spreadsheet);
        $headerRow = CaSalesExportProfile::HEADER_ROW;
        $heights = CaSalesExportProfile::TEMPLATE_HEIGHTS;
        $sheet->getRowDimension($headerRow)->setRowHeight($heights['header']);

        foreach ($columns as $c => $column) {
            $letter = Coordinate::stringFromColumnIndex($c + 1);
            $sheet->getColumnDimension($letter)->setWidth(CaSalesExportProfile::TEMPLATE_WIDTHS[$column['key']] ?? CaSalesExportProfile::TEMPLATE_DEFAULT_WIDTH);
            $cell = $sheet->getCell([$c + 1, $headerRow])->setXfIndex($xf['header' . self::edge($c)]);
            if ($column['header'] !== '') {
                $cell->setValueExplicit($column['header'], DataType::TYPE_STRING);
            } // an unnamed template column keeps its styled header cell with no value — never an invented label or a space
        }

        $r = $headerRow + 1;
        foreach ($rows as $row) {
            $sheet->getRowDimension($r)->setRowHeight($heights['item']);
            foreach ($columns as $c => $column) {
                $edge = self::edge($c);
                // A blank template column is never given a value, whatever the row carries.
                $value = ($column['type'] ?? null) === 'blank' ? null : ($row['cells'][$column['key']] ?? null);
                if ($value === null) {
                    $sheet->getCell([$c + 1, $r])->setXfIndex($xf['blank' . $edge]); // styled like the sheet, no value
                    continue;
                }
                if ($column['type'] === 'number' || ($column['type'] === 'code' && self::isPlainNumber($value))) {
                    $sheet->getCell([$c + 1, $r])->setValueExplicit($value + 0, DataType::TYPE_NUMERIC)->setXfIndex($xf['number']);
                    continue;
                }
                $style = ($column['type'] === 'date' ? 'date' : 'text' . $edge) . (self::looksLikeFormula($value) ? 'Q' : '');
                $sheet->getCell([$c + 1, $r])->setValueExplicit($value, DataType::TYPE_STRING)->setXfIndex($xf[$style]);
            }
            $r++;
        }

        $path = tempnam(sys_get_temp_dir(), 'caexp');
        try {
            (new Xlsx($spreadsheet))->save($path);
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $spreadsheet->disconnectWorksheets();

        return $bytes;
    }

    public static function looksLikeFormula(string $value): bool
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true);
    }

    /** An identifier that survives as a number: digits only, no leading zero, at most 15 digits (Excel's precision). */
    public static function isPlainNumber(string $value): bool
    {
        return preg_match('/^[1-9][0-9]{0,14}$/', $value) === 1;
    }

    /** The sheet draws a darker line between columns A and B, so A and B have their own border variants. */
    private static function edge(int $columnIndex): string
    {
        return $columnIndex === 0 ? 'A' : ($columnIndex === 1 ? 'B' : '');
    }

    /**
     * The sheet's cell formats, registered once: name => xf index. Q variants add the quote prefix for formula-like text.
     *
     * @return array<string,int>
     */
    private static function styles(Spreadsheet $spreadsheet): array
    {
        $c = CaSalesExportProfile::TEMPLATE_COLOURS;
        [$cellFont, $cellSize] = CaSalesExportProfile::TEMPLATE_FONTS['cells'];
        [$sheetFont, $sheetSize] = CaSalesExportProfile::TEMPLATE_FONTS['sheet'];
        $line = static fn (string $colour): array => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => $c[$colour]]];
        $borders = static fn (string $left, string $right, string $top, string $bottom): array => ['borders' => [
            'left' => $line($left), 'right' => $line($right), 'top' => $line($top), 'bottom' => $line($bottom)]];
        $font = static fn (string $name, int $size, bool $bold, string $colour): array => ['font' => ['name' => $name, 'size' => $size, 'bold' => $bold, 'color' => ['argb' => $c[$colour]]]];
        $bottomWrap = ['vertical' => Alignment::VERTICAL_BOTTOM, 'wrapText' => true];
        $asText = ['numberFormat' => ['formatCode' => NumberFormat::FORMAT_TEXT]];
        $general = ['numberFormat' => ['formatCode' => NumberFormat::FORMAT_GENERAL]];

        // Row 1: headers.
        $defs = [];
        $header = $font($cellFont, $cellSize, true, 'header_text') + $asText + ['alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT] + $bottomWrap];
        $defs['headerA'] = $header + $borders('grid', 'dark', 'dark', 'grid');
        $defs['headerB'] = $header + $borders('dark', 'grid', 'dark', 'grid');
        $defs['header'] = $header + $borders('grid', 'grid', 'dark', 'grid');
        // Item rows.
        $text = $font($cellFont, $cellSize, false, 'text') + $asText + ['alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT] + $bottomWrap];
        $blank = $font($sheetFont, $sheetSize, false, 'text') + $general + ['alignment' => $bottomWrap];
        foreach (['A' => $borders('grid', 'dark', 'grid', 'grid'), 'B' => $borders('dark', 'grid', 'grid', 'grid'), '' => $borders('grid', 'grid', 'grid', 'grid')] as $edge => $b) {
            $defs["text$edge"] = $text + $b;
            $defs["text{$edge}Q"] = $text + $b + ['quotePrefix' => true];
            $defs["blank$edge"] = $blank + $b;
        }
        $all = $borders('grid', 'grid', 'grid', 'grid');
        $defs['number'] = $font($cellFont, $cellSize, false, 'text') + $general + ['alignment' => $bottomWrap] + $all;
        $defs['date'] = $font($cellFont, $cellSize, false, 'text') + $asText + ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT] + $bottomWrap] + $all;
        $defs['dateQ'] = $defs['date'] + ['quotePrefix' => true];

        $xf = [];
        foreach ($defs as $name => $def) {
            $style = new Style();
            $style->applyFromArray($def);
            $spreadsheet->addCellXf($style);
            $xf[$name] = $style->getIndex();
        }

        return $xf;
    }
}
