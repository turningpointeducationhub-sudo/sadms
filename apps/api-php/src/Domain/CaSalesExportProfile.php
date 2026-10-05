<?php declare(strict_types=1);

namespace App\Domain;

/**
 * The CA / Tally sales-import column profile — the ONE place the export's shape is decided.
 *
 * Source: the CA's reference file "SALES IMPORT (1).csv" (35 named columns, numbered 1..44 in its footer row).
 * FINAL CONTRACT (client-confirmed 2026-10-05): 21 columns, contiguous A..U, in the order below, from original
 * columns 1, 2, 4, 7, 8, 11, 12, 13, 20, 21, 22, 23, 24, 26, 28, 29, 30, 31, 32, 33, 34. Headers are exact
 * (spelling and capitalisation preserved). "P.O. Ddate" and "pcode" were removed by the client; "IGST Amt"
 * (column 29) was added.
 *
 * The format settings below (sheet name, date and number display, first-row placement of invoice-level values)
 * are implementation defaults retained at the client's request, pending a successful CA test import.
 *
 * VERSION every change to this file: the version string is stored with each generated batch, and old batches
 * keep their own version and original bytes — they are never regenerated in a newer layout.
 */
final class CaSalesExportProfile
{
    public const VERSION = 'ca-sales-v2;cols=21;inv=first_row';

    /**
     * Total Invoice Value and Rounded off are invoice-level figures, written on the first item row of each
     * invoice only and left empty on the rest — summing either column counts each invoice exactly once.
     * (Left to our judgement by the client; retained.) 'EVERY_ROW' is kept only as a documented alternative.
     */
    public const INVOICE_LEVEL_VALUES = 'FIRST_ROW'; // 'FIRST_ROW' | 'EVERY_ROW'

    public const SHEET_NAME = 'Sales Import';

    /** Real Excel date cells shown like the reference file ("21-Nov-25"). */
    public const DATE_FORMAT = 'dd-mmm-yy';

    /**
     * Display formats only — the cell holds the exact stored value. Amounts are stored to 2 dp, so "0.00" never
     * hides a digit. Rates use "0.00#" so a half-rate such as 0.125 (from 0.25 %) is not displayed as 0.13.
     */
    public const AMOUNT_FORMAT = '0.00';
    public const RATE_FORMAT = '0.00#';
    public const QTY_FORMAT = 'General';

    /**
     * Columns, in output order: [original column number, exact header, field key, cell type].
     * Cell types: text (explicit string cell), number (numeric cell), date (Excel date cell).
     */
    private const COLUMNS = [
        [1,  'GSTIN/UIN of Recipient', 'gstin',          'text'],
        [2,  'Party Name',             'party_name',     'text'],
        [4,  'Add1',                   'add1',           'text'],
        [7,  'City',                   'city',           'text'],
        [8,  'Pin_Code',               'pin_code',       'text'],
        [11, 'Invoice Number',         'invoice_number', 'text'],
        [12, 'Invoice date',           'invoice_date',   'date'],
        [13, 'Total Invoice Value',    'total_value',    'number'],
        [20, 'stock item name',        'item_name',      'text'],
        [21, 'Stock Item Gst Rate',    'item_gst_rate',  'number'],
        [22, 'Qty',                    'qty',            'number'],
        [23, 'Unit',                   'unit',           'text'],
        [24, 'Item Rate',              'item_rate',      'number'],
        [26, 'Taxable Value',          'taxable_value',  'number'],
        [28, 'IGST Rate',              'igst_rate',      'number'],
        [29, 'IGST Amt',               'igst_amt',       'number'],
        [30, 'CGST Rate',              'cgst_rate',      'number'],
        [31, 'CGST Amt',               'cgst_amt',       'number'],
        [32, 'SGST Rate',              'sgst_rate',      'number'],
        [33, 'SGST Amt',               'sgst_amt',       'number'],
        [34, 'Rounded off',            'rounded_off',    'number'],
    ];

    /** Where each column comes from — shown in the app beside the preview, never written into the workbook. */
    private const SOURCES = [
        'gstin' => 'Buyer GSTIN frozen at issue (invoice_issue_snapshots); legacy invoices: current retailers.gstin. Empty = unregistered',
        'party_name' => 'Shop name frozen at issue; legacy invoices: current retailers.shop_name',
        'add1' => 'Address line 1 only of the invoice\'s delivery address, frozen at issue; legacy: current address line 1. Line 2 is never appended',
        'city' => 'City of the delivery address, frozen at issue; legacy: current',
        'pin_code' => 'PIN of the delivery address, frozen at issue; legacy: current (text, leading zeros kept)',
        'invoice_number' => 'Invoice number as issued (invoices.invoice_number)',
        'invoice_date' => 'India business date frozen at issue; legacy: Asia/Kolkata date of invoices.invoice_date',
        'total_value' => 'Frozen invoice total (invoices.total_amount) — first item row only',
        'item_name' => 'Product name as captured on the order line (order_items.product_name), Unicode as stored',
        'item_gst_rate' => 'GST rate captured on the order line (order_items.tax_rate)',
        'qty' => 'Quantity on the order line',
        'unit' => 'Unit code captured on the order line',
        'item_rate' => 'Unit price captured on the order line (order_items.unit_price) — may be GST-inclusive or before discount',
        'taxable_value' => 'Line taxable value as stored (order_items.taxable_amount) — already after the line discount',
        'igst_rate' => 'Line GST rate on an inter-state invoice; 0 on an intra-state invoice',
        'igst_amt' => 'Line IGST as recorded (order_items.igst_amount) — never recalculated',
        'cgst_rate' => 'Half the line GST rate on an intra-state invoice; 0 on an inter-state invoice',
        'cgst_amt' => 'Line CGST as recorded (order_items.cgst_amount)',
        'sgst_rate' => 'Half the line GST rate on an intra-state invoice; 0 on an inter-state invoice',
        'sgst_amt' => 'Line SGST as recorded (order_items.sgst_amount)',
        'rounded_off' => 'Frozen invoice round-off (invoices.round_off) — first item row only',
    ];

    /** @return list<array{original:int,header:string,key:string,type:string,letter:string,source:string}> */
    public static function columns(): array
    {
        $columns = [];
        foreach (self::COLUMNS as $i => [$original, $header, $key, $type]) {
            $columns[] = ['original' => $original, 'header' => $header, 'key' => $key, 'type' => $type,
                'letter' => self::letter($i + 1), 'source' => self::SOURCES[$key]];
        }

        return $columns;
    }

    /** @return list<string> */
    public static function headers(): array
    {
        return array_column(self::columns(), 'header');
    }

    /** Stored with every batch, so a re-downloaded file can always be traced to the rules that produced it. */
    public static function version(): string
    {
        return self::VERSION;
    }

    /**
     * What still needs the CA, shown in the app. Every column decision is now client-confirmed; only the
     * importer test itself remains.
     *
     * @return list<array{key:string,title:string,detail:string}>
     */
    public static function openDecisions(): array
    {
        return [
            ['key' => 'ca_test_import', 'title' => 'Awaiting the CA\'s test import',
                'detail' => 'The 21-column layout is client-confirmed. Sheet "' . self::SHEET_NAME . '", Excel dates shown as dd-mmm-yy, '
                    . 'amounts shown to 2 decimals and totals on the first item row are implementation defaults until the CA imports a test file successfully.'],
        ];
    }

    private static function letter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }
}
