<?php declare(strict_types=1);

namespace App\Domain;

/**
 * The CA / Tally sales-import column profile — the ONE place the export's shape is decided. The workbook writer
 * and the on-screen preview both read it.
 *
 * Source: the CA's "SALES IMPORT (3).csv" (received 2026-11-02; byte-identical to the "SALES IMPORT (2).csv" the v3
 * layout was taken from) — 44 columns A..AR: 35 named columns (A..AI) followed by 9 unnamed ones (AJ..AR). Headers are
 * in row 1, so invoice rows start in row 2. Its sample transactions, its blank separator row and its numbered 1..44
 * guide row are reference material, not part of the layout.
 *
 * v5 (2026-11-02, client: "use this supplied template exactly, populate verified available SADMS data, leave
 * unavailable values blank"): the CSV's 44 columns with exact headers ("GSTIN/UIN of Recipient", "P.O. Ddate"…) and
 * headers in row 1 — v4's empty first row and its shortened "N of Recipient" header are gone. Filled from recorded
 * invoice facts: everything v4 filled (incl. HSN, GST State Code, Place Of Supply (State), line Cess Amount) plus
 * Stock Item Gst Rate (line GST rate) and Discount (the line's recorded discount percentage — the CSV's Discount is a
 * percentage: 10 x 325 less 28.5 % = 2323.75). Columns with no recorded SADMS fact keep their header and stay blank.
 *
 * The CSV cannot carry Excel formatting, so the presentation of the live v4 file is kept where it still fits: sheet
 * name, fonts, borders, "General" numbers, identifiers numeric unless a digit would be lost, and the invoice date as
 * the text "21-Nov-25" (the CSV's visible dd-mmm-yy). Total Invoice Value and Rounded off stay on the first item row.
 *
 * v6 (2026-12-05, client: "fill the existing PCode column with the mobile number of the retailer named in Party Name"):
 * only column C changes. pcode = the registered mobile (retailers.phone, the "Mobile" field of the retailer form) of the
 * retailer the invoice belongs to (invoices.retailer_id), never matched by name. Text cell, value as stored (leading
 * zero / +91 kept). Empty when the retailer has no mobile. Every other column, header, order and format is unchanged.
 *
 * VERSION every change to this file: the version string is stored with each generated batch, and old batches
 * keep their own version and original bytes — they are never regenerated in a newer layout.
 */
final class CaSalesExportProfile
{
    /** At most 60 characters: ca_export_batches.profile_version is VARCHAR(60). */
    public const VERSION = 'ca-sales-v6;cols=44;layout=ca-import;hdr=row1;inv=first_row';

    /** As in the CA's CSV: headers in row 1, invoice rows from row 2. */
    public const HEADER_ROW = 1;

    /**
     * Total Invoice Value and Rounded off are invoice-level figures, written on the first item row of each
     * invoice only and left empty on the rest — summing either column counts each invoice exactly once.
     * (The CSV leaves both blank, so it sets no other rule; retained.) 'EVERY_ROW' is kept only as a documented alternative.
     */
    public const INVOICE_LEVEL_VALUES = 'FIRST_ROW'; // 'FIRST_ROW' | 'EVERY_ROW'

    /** Not set by the CSV; the live v4 file's sheet name is kept. */
    public const SHEET_NAME = 'Sheet 1';

    /** The invoice date as TEXT like the CSV's "21-Nov-25": PHP format d-M-y (two-digit day, English month, two-digit year). */
    public const DATE_TEXT_FORMAT = 'd-M-y';

    /** Column widths (Excel character units) by field — v4's widths, kept for the same fields; every other column TEMPLATE_DEFAULT_WIDTH. */
    public const TEMPLATE_WIDTHS = ['gstin' => 19.8359, 'party_name' => 36.7109, 'add1' => 47.9922, 'add2' => 44.8828, 'city' => 22.9766, 'item_name' => 38.3125];
    public const TEMPLATE_DEFAULT_WIDTH = 16.3516;

    /** Row heights (points): the header row, item rows. */
    public const TEMPLATE_HEIGHTS = ['header' => 26.55, 'item' => 13.35];

    /** Colours and fonts (v4's). */
    public const TEMPLATE_COLOURS = ['grid' => 'FFA5A5A5', 'dark' => 'FF3F3F3F', 'header_text' => 'FFDD0706', 'text' => 'FF000000'];
    public const TEMPLATE_FONTS = ['sheet' => ['Helvetica Neue', 10], 'cells' => ['Times Roman', 11]];
    /** Print setup and defaults (v4's): margins (inches), portrait at 72 %, centred page-number footer, default row/column size. */
    public const TEMPLATE_PAGE = ['margins' => ['left' => 0.5, 'right' => 0.5, 'top' => 0.75, 'bottom' => 0.75, 'header' => 0.277778, 'footer' => 0.277778],
        'scale' => 72, 'footer' => '&C&"Helvetica Neue,Regular"&12&K000000&P', 'default_row_height' => 19.9, 'default_col_width' => 16.3333];

    /**
     * Columns, in output order = template order: [template column number, exact header, field key, cell type].
     * Cell types: text (string cell), number (numeric cell, General), date (the invoice date as text, right-aligned),
     * code (identifier: numeric when all digits without a leading zero, otherwise text), blank (header only; no SADMS
     * fact, every data cell has no value). An unnamed template column has an empty header and no header value.
     */
    private const COLUMNS = [
        [1,  'GSTIN/UIN of Recipient',  'gstin',           'text'],
        [2,  'Party Name',              'party_name',      'text'],
        [3,  'pcode',                   'pcode',           'text'],
        [4,  'Add1',                    'add1',            'text'],
        [5,  'Add2',                    'add2',            'blank'],
        [6,  'Add3',                    'add3',            'blank'],
        [7,  'City',                    'city',            'text'],
        [8,  'Pin_Code',                'pin_code',        'code'],
        [9,  'P.O. No.',                'po_no',           'blank'],
        [10, 'P.O. Ddate',              'po_date',         'blank'],
        [11, 'Invoice Number',          'invoice_number',  'text'],
        [12, 'Invoice date',            'invoice_date',    'date'],
        [13, 'Total Invoice Value',     'total_value',     'number'],
        [14, 'Place Of Supply (State)', 'place_of_supply', 'text'],
        [15, 'GST State Code',          'gst_state_code',  'code'],
        [16, 'Reverse Charge',          'reverse_charge',  'blank'],
        [17, 'Invoice Type',            'invoice_type',    'blank'],
        [18, 'E-Commerce GSTIN',        'ecommerce_gstin', 'blank'],
        [19, 'Cess Amount',             'cess_amount',     'number'],
        [20, 'stock item name',         'item_name',       'text'],
        [21, 'Stock Item Gst Rate',     'item_gst_rate',   'number'],
        [22, 'Qty',                     'qty',             'number'],
        [23, 'Unit',                    'unit',            'text'],
        [24, 'Item Rate',               'item_rate',       'number'],
        [25, 'Discount',                'discount',        'number'],
        [26, 'Taxable Value',           'taxable_value',   'number'],
        [27, 'HSN',                     'hsn',             'code'],
        [28, 'IGST Rate',               'igst_rate',       'number'],
        [29, 'IGST Amt',                'igst_amt',        'number'],
        [30, 'CGST Rate',               'cgst_rate',       'number'],
        [31, 'CGST Amt',                'cgst_amt',        'number'],
        [32, 'SGST Rate',               'sgst_rate',       'number'],
        [33, 'SGST Amt',                'sgst_amt',        'number'],
        [34, 'Rounded off',             'rounded_off',     'number'],
        [35, 'HSN DESC',                'hsn_desc',        'blank'],
        [36, '',                        'unnamed_36',      'blank'],
        [37, '',                        'unnamed_37',      'blank'],
        [38, '',                        'unnamed_38',      'blank'],
        [39, '',                        'unnamed_39',      'blank'],
        [40, '',                        'unnamed_40',      'blank'],
        [41, '',                        'unnamed_41',      'blank'],
        [42, '',                        'unnamed_42',      'blank'],
        [43, '',                        'unnamed_43',      'blank'],
        [44, '',                        'unnamed_44',      'blank'],
    ];

    private const UNNAMED_SOURCE = 'Unnamed CA template column — no header, always empty';

    /** Where each column comes from — shown in the app beside the preview, never written into the workbook. */
    private const SOURCES = [
        'gstin' => 'Buyer GSTIN frozen at issue (invoice_issue_snapshots); legacy invoices: current retailers.gstin. Empty = unregistered',
        'party_name' => 'Shop name frozen at issue; legacy invoices: current retailers.shop_name',
        'pcode' => 'Registered mobile of the invoice\'s retailer (retailers.phone, linked by invoices.retailer_id — never by name), as text exactly as stored. Empty when the retailer has no mobile',
        'add1' => 'Address line 1 only of the invoice\'s delivery address, frozen at issue; legacy: current address line 1. Line 2 is never appended',
        'add2' => 'Left empty — address line 2 is not frozen at issue and is not printed on the invoice',
        'add3' => 'Left empty — SADMS has no third address line',
        'city' => 'City of the delivery address, frozen at issue; legacy: current',
        'pin_code' => 'PIN of the delivery address, frozen at issue; legacy: current. Number; text if it has a leading zero or a non-digit',
        'po_no' => 'Left empty — SADMS does not record the buyer\'s purchase order number',
        'po_date' => 'Left empty — SADMS does not record the buyer\'s purchase order date',
        'invoice_number' => 'Invoice number as issued (invoices.invoice_number)',
        'invoice_date' => 'India business date frozen at issue; legacy: Asia/Kolkata date of invoices.invoice_date. Text "21-Nov-25" as in the CSV',
        'total_value' => 'Frozen invoice total (invoices.total_amount) — first item row only',
        'place_of_supply' => 'State name of the code in GST State Code (statutory GST state-code list). Empty when the code is missing or not in the list',
        'gst_state_code' => 'Place of supply frozen on the invoice at issue (invoices.place_of_supply). Number (27); codes 01-09 stay text',
        'reverse_charge' => 'Left empty — SADMS does not record reverse charge',
        'invoice_type' => 'Left empty — SADMS does not record a Tally invoice type',
        'ecommerce_gstin' => 'Left empty — SADMS does not record an e-commerce operator',
        'cess_amount' => 'Line cess as recorded (order_items.cess_amount), every item row like the other tax amounts. An invoice with non-zero cess is still blocked',
        'item_name' => 'Product name as captured on the order line (order_items.product_name), Unicode as stored',
        'item_gst_rate' => 'GST rate captured on the order line (order_items.tax_rate) — not the product\'s current rate',
        'qty' => 'Quantity on the order line',
        'unit' => 'Unit code captured on the order line',
        'item_rate' => 'Unit price captured on the order line (order_items.unit_price) — may be GST-inclusive or before discount',
        'discount' => 'Discount PERCENTAGE recorded on the order line (order_items.discount_percent; 0 = no discount). Empty, with a warning, if the line\'s stored discount amount does not match it',
        'taxable_value' => 'Line taxable value as stored (order_items.taxable_amount) — already after the line discount',
        'hsn' => 'HSN code captured on the order line when the order was placed (order_items.hsn_code). Number; text if it has a leading zero. Empty when none was recorded',
        'igst_rate' => 'Line GST rate on an inter-state invoice; 0 on an intra-state invoice',
        'igst_amt' => 'Line IGST as recorded (order_items.igst_amount) — never recalculated',
        'cgst_rate' => 'Half the line GST rate on an intra-state invoice; 0 on an inter-state invoice',
        'cgst_amt' => 'Line CGST as recorded (order_items.cgst_amount)',
        'sgst_rate' => 'Half the line GST rate on an intra-state invoice; 0 on an inter-state invoice',
        'sgst_amt' => 'Line SGST as recorded (order_items.sgst_amount)',
        'rounded_off' => 'Frozen invoice round-off (invoices.round_off) — first item row only',
        'hsn_desc' => 'Left empty — SADMS records no HSN description (the product name is not one)',
    ];

    /**
     * GST state / union-territory codes in force (GSTN list), spelled as on the GST portal. Codes no longer issued
     * (25 Daman and Diu, 28 undivided Andhra Pradesh) and non-state codes (97, 99) are deliberately absent: such an
     * invoice keeps its code and gets an empty state name, with a warning.
     */
    private const GST_STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
        '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
        '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands',
        '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
    ];

    /** @return list<array{original:int,header:string,key:string,type:string,letter:string,source:string}> */
    public static function columns(): array
    {
        $columns = [];
        foreach (self::COLUMNS as $i => [$original, $header, $key, $type]) {
            $columns[] = ['original' => $original, 'header' => $header, 'key' => $key, 'type' => $type,
                'letter' => self::letter($i + 1),
                'source' => self::SOURCES[$key] ?? ($header === '' ? self::UNNAMED_SOURCE : throw new \LogicException("No source for $key"))];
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

    /** State name for a stored 2-digit GST state code; null when the code is empty or not a current state code. */
    public static function gstStateName(?string $code): ?string
    {
        return $code === null ? null : (self::GST_STATES[trim($code)] ?? null);
    }

    /**
     * What is still open, shown in the app. The layout follows the CA's CSV as supplied; only the importer test remains.
     *
     * @return list<array{key:string,title:string,detail:string}>
     */
    public static function openDecisions(): array
    {
        return [
            ['key' => 'ca_test_import', 'title' => 'Not yet imported into Tally',
                'detail' => 'The file follows the CA\'s SALES IMPORT CSV (44 columns A..AR, the last 9 unnamed; headers in row 1) as an Excel workbook, sheet "' . self::SHEET_NAME . '". '
                    . 'The CSV sets no file format, cell types or sheet name. Treat it as unconfirmed until the CA reports a successful test import.'],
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
