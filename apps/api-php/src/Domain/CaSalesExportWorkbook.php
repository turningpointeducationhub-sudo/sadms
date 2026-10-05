<?php declare(strict_types=1);

namespace App\Domain;

// Same scoped Composer load as OrderExportController — only requests that build this workbook pay for it.
require_once __DIR__ . '/../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The CA / Tally import workbook: one worksheet, row 1 = the selected headers, row 2 onward = one row per
 * invoice line. Nothing else — no title, serial-number column, totals footer, sample data or trailing unnamed
 * columns. Validation messages and batch metadata stay in the application, never in this sheet.
 *
 * Cell types are explicit: identifiers (GSTIN, pcode, PIN, invoice number, names, unit) are TEXT cells, so
 * leading zeros survive and nothing is reinterpreted as a number or date; amounts, rates and quantities are
 * NUMERIC cells; dates are real Excel date cells. No value is ever written as a formula — text that starts
 * with = + - @ is stored as a literal string and additionally carries Excel's quote-prefix flag, so it stays
 * literal even if someone edits the cell.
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
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(CaSalesExportProfile::SHEET_NAME);

        foreach ($columns as $c => $column) {
            $sheet->getCell([$c + 1, 1])->setValueExplicit($column['header'], DataType::TYPE_STRING);
        }

        $r = 2;
        foreach ($rows as $row) {
            foreach ($columns as $c => $column) {
                $value = $row['cells'][$column['key']] ?? null;
                if ($value === null) {
                    continue; // a truly empty cell, not an empty string
                }
                $cell = $sheet->getCell([$c + 1, $r]);

                switch ($column['type']) {
                    case 'number':
                        $cell->setValueExplicit((float) $value, DataType::TYPE_NUMERIC);
                        $cell->getStyle()->getNumberFormat()->setFormatCode(match ($column['key']) {
                            'qty' => CaSalesExportProfile::QTY_FORMAT,
                            'item_gst_rate', 'igst_rate', 'cgst_rate', 'sgst_rate' => CaSalesExportProfile::RATE_FORMAT,
                            default => CaSalesExportProfile::AMOUNT_FORMAT,
                        });
                        break;
                    case 'date':
                        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
                        $cell->setValueExplicit(ExcelDate::PHPToExcel($date), DataType::TYPE_NUMERIC);
                        $cell->getStyle()->getNumberFormat()->setFormatCode(CaSalesExportProfile::DATE_FORMAT);
                        break;
                    default:
                        $cell->setValueExplicit($value, DataType::TYPE_STRING);
                        if (self::looksLikeFormula($value)) {
                            $cell->getStyle()->setQuotePrefix(true);
                        }
                }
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
}
