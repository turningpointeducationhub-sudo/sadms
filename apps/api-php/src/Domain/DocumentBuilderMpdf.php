<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Gst;
use App\Support\Money;

/**
 * Staged mPDF document builder — non-live, for visual comparison testing.
 *
 * This is a drop-in rendering replacement for DocumentBuilder (FPDF). It uses
 * the isolated mPDF runtime at vendor/mpdf_staging/ and the Lohit Devanagari
 * font for correct rendering of Hindi / Marathi / Devanagari product names.
 *
 * UTF-8 end-to-end: NO iconv('UTF-8','windows-1252//TRANSLIT') transliteration.
 * All dynamic content passes through a UTF-8-safe HTML escape helper.
 *
 * NOT connected to any live routes. NOT wired into DocumentController.
 */
final class DocumentBuilderMpdf
{
    // Lifted from the application's palette so print and screen agree.
    private const BRAND = [30, 95, 142];        // primary blue
    private const BRAND_DARK = [21, 67, 100];   // masthead keyline
    private const INK = [26, 42, 56];           // body text
    private const MUTED = [122, 136, 150];      // labels, captions
    private const HAIRLINE = [219, 228, 236];   // table and panel rules
    private const PANEL = [246, 249, 252];      // panel and zebra fill

    private const PAGE_W = 210.0;
    private const MARGIN = 12.0;
    private const CONTENT_W = self::PAGE_W - (self::MARGIN * 2);   // 186mm

    private \Mpdf\Mpdf $mpdf;
    private string $mpdfBase;
    private string $documentTitle = '';
    private string $documentSubtitle = '';
    private array $tenant = [];
    private bool $showPricing = true;

    /**
     * UTF-8-safe HTML escape — replaces clean() which used iconv to windows-1252
     * and mangled Devanagari into ????.
     */
    private static function esc(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', ',');
    }

    /** Trailing zeros on a quantity are noise on a printed page. */
    private static function qty(?string $value): string
    {
        $trimmed = rtrim(rtrim((string) $value, '0'), '.');
        return $trimmed === '' ? '0' : $trimmed;
    }

    private function __construct()
    {
        $this->mpdfBase = dirname(__DIR__, 2) . '/vendor/mpdf_staging';

        $this->mpdf = new \Mpdf\Mpdf([
            'fontdata' => [
                'lohit' => [
                    'R' => 'Lohit-Devanagari.ttf',
                    'B' => 'Lohit-Devanagari.ttf',
                ],
            ],
            'fontDir' => [$this->mpdfBase . '/ttfonts'],
            'default_font' => 'lohit',
            'tempDir' => $this->mpdfBase . '/tmp',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $this->mpdf->SetDisplayMode('default');
    }

    public function configure(string $title, array $tenant, bool $showPricing = true, string $subtitle = ''): void
    {
        $this->documentTitle = $title;
        $this->documentSubtitle = $subtitle;
        $this->tenant = $tenant;
        $this->showPricing = $showPricing;
    }

    // -----------------------------------------------------------------
    // Helper: build the HTML for the masthead + first page setup
    // -----------------------------------------------------------------
    private function headerHtml(): string
    {
        $brandRgb = implode(',', self::BRAND);
        $brandDarkRgb = implode(',', self::BRAND_DARK);
        $inkRgb = implode(',', self::INK);

        $address = array_filter([
            $this->tenant['address_line1'] ?? null,
            $this->tenant['city'] ?? null,
            $this->tenant['pincode'] ?? null,
        ]);

        $identity = array_filter([
            ($this->tenant['gstin'] ?? '') !== '' ? 'GSTIN ' . $this->tenant['gstin'] : null,
            ($this->tenant['phone'] ?? '') !== '' ? 'Phone ' . $this->tenant['phone'] : null,
        ]);

        return sprintf(
            '<div style="margin:0;padding:0;">
                <table width="100%%" style="border-collapse:collapse;margin-bottom:8px;">
                    <tr>
                        <td style="background:rgb(%s);padding:12px 16px;">
                            <table width="100%%" style="border-collapse:collapse;">
                                <tr>
                                    <td style="color:#ffffff;">
                                        <span style="font-family:helvetica;font-size:16px;font-weight:bold;">%s</span>
                                        %s
                                        %s
                                    </td>
                                    <td style="text-align:right;">
                                        <span style="font-family:lohit;font-size:14px;font-weight:bold;color:#ffffff;">%s</span>
                                        %s
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr><td style="background:rgb(%s);height:1px;"></td></tr>
                </table>
            </div>',
            $brandRgb,
            self::esc($this->tenant['name'] ?? ''),
            $address !== [] ? '<div style="font-family:helvetica;font-size:8px;color:#ffffff;margin-top:2px;">' . self::esc(implode(', ', $address)) . '</div>' : '',
            $identity !== [] ? '<div style="font-family:helvetica;font-size:8px;color:#ffffff;margin-top:2px;">' . self::esc(implode('   -   ', $identity)) . '</div>' : '',
            strtoupper($this->documentTitle),
            $this->documentSubtitle !== '' ? '<div style="font-family:lohit;font-size:8px;color:#ffffff;text-align:right;margin-top:2px;">' . self::esc($this->documentSubtitle) . '</div>' : '',
            $brandDarkRgb
        );
    }

    private function footerHtml(): string
    {
        return sprintf(
            '<div style="margin-top:10px;border-top:0.2mm solid rgb(%s);font-family:helvetica;font-size:7px;color:rgb(%s);">
                <table width="100%%" style="border-collapse:collapse;">
                    <tr>
                        <td width="50%%">Computer-generated document.</td>
                        <td width="50%%" style="text-align:right;">Page {PAGENO} of {nbpg}</td>
                    </tr>
                </table>
            </div>',
            implode(',', self::HAIRLINE),
            implode(',', self::MUTED)
        );
    }

    private function panelHtml(string $title, array $rows, string $align = 'left'): string
    {
        $html = sprintf(
            '<table width="100%%" style="border-collapse:collapse;border:0.2mm solid rgb(%s);background:rgb(%s);margin-bottom:4px;">
                <tr><td style="padding:4px 8px;">
                    <span style="font-family:helvetica;font-size:7.8px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>',
            implode(',', self::BRAND_DARK),
            implode(',', self::PANEL),
            implode(',', self::BRAND),
            strtoupper(self::esc($title))
        );

        foreach ($rows as [$label, $value]) {
            if ($label === '') {
                $html .= sprintf(
                    '<tr><td style="padding:0 8px;"><span style="font-family:lohit;font-size:8.5px;color:rgb(%s);">%s</span></td></tr>',
                    implode(',', self::INK),
                    self::esc($value)
                );
            } else {
                $html .= sprintf(
                    '<tr><td style="padding:0 8px;">
                        <span style="font-family:helvetica;font-size:8px;color:rgb(%s);">%s</span>
                        <span style="font-family:lohit;font-size:8.5px;font-weight:bold;color:rgb(%s);">%s</span>
                    </td></tr>',
                    implode(',', self::MUTED),
                    self::esc($label),
                    implode(',', self::INK),
                    self::esc($value)
                );
            }
        }

        $html .= '</table>';
        return $html;
    }

    private function tableHeadHtml(array $columns): string
    {
        $cells = '';
        foreach ($columns as $column) {
            $align = $column[2] ?? 'L';
            $alignMap = ['L' => 'left', 'R' => 'right', 'C' => 'center'];
            $cells .= sprintf(
                '<td style="text-align:%s;"><span style="font-family:helvetica;font-size:7.6px;font-weight:bold;color:#ffffff;">%s</span></td>',
                $alignMap[$align],
                strtoupper(self::esc($column[0]))
            );
        }
        return sprintf(
            '<tr style="background:rgb(%s);">%s</tr>',
            implode(',', self::BRAND),
            $cells
        );
    }

    private function tableRowHtml(array $columns, array $values, int $index, float $height = 6.0): string
    {
        $bgStyle = $index % 2 === 1 ? sprintf(' style="background:rgb(%s);"', implode(',', self::PANEL)) : '';
        $cells = '';
        foreach ($columns as $i => $column) {
            $align = $column[2] ?? 'L';
            $alignMap = ['L' => 'left', 'R' => 'right', 'C' => 'center'];
            $font = ($i === 1 || $i === 0) ? 'lohit' : 'helvetica';
            $fontSize = $font === 'lohit' ? '8px' : '8px';
            $cells .= sprintf(
                '<td align="%s" style="padding:3px 2px;"><span style="font-family:%s;font-size:%s;color:rgb(%s);">%s</span></td>',
                $alignMap[$align],
                $font,
                $fontSize,
                implode(',', self::INK),
                self::esc($values[$i] ?? '')
            );
        }
        return sprintf('<tr%s>%s</tr>', $bgStyle, $cells);
    }

    private function totalsHtml(array $rows, string $grandLabel, string $grandValue): string
    {
        $html = '';
        foreach ($rows as [$label, $value]) {
            $html .= sprintf(
                '<tr><td style="text-align:right;padding:2px 4px;">
                    <span style="font-family:helvetica;font-size:8.5px;color:rgb(%s);">%s</span>
                </td><td style="text-align:right;padding:2px 4px;">
                    <span style="font-family:lohit;font-size:8.5px;color:rgb(%s);">%s</span>
                </td></tr>',
                implode(',', self::MUTED),
                self::esc($label),
                implode(',', self::INK),
                self::esc($value)
            );
        }

        $html .= sprintf(
            '<tr><td style="text-align:right;padding:3px 4px;">
                <span style="font-family:helvetica;font-size:9px;font-weight:bold;color:#ffffff;">%s</span>
            </td><td style="text-align:right;padding:3px 4px;">
                <span style="font-family:lohit;font-size:11px;font-weight:bold;color:#ffffff;">Rs. %s</span>
            </td></tr>',
            strtoupper(self::esc($grandLabel)),
            self::esc($grandValue)
        );

        return sprintf(
            '<table width="264" style="border-collapse:collapse;background:rgb(%s);margin-top:4px;">%s</table>',
            implode(',', self::BRAND),
            $html
        );
    }

    private function noteHtml(string $label, string $body): string
    {
        return sprintf(
            '<table width="100%%" style="border-collapse:collapse;border:0.2mm solid rgb(%s);background:rgb(%s);margin-top:8px;">
                <tr><td style="padding:2px 8px;">
                    <span style="font-family:helvetica;font-size:7.2px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>
                <tr><td style="padding:0 8px;">
                    <span style="font-family:lohit;font-size:9px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>
            </table>',
            implode(',', self::HAIRLINE),
            implode(',', self::PANEL),
            implode(',', self::BRAND),
            strtoupper(self::esc($label)),
            implode(',', self::INK),
            self::esc($body)
        );
    }

    private function signatureHtml(string $tenantName, string $caption = 'Authorised signatory'): string
    {
        return sprintf(
            '<div style="margin-top:16px;text-align:right;font-family:helerica;font-size:8.5px;">
                <div>For %s</div>
                <div style="font-family:helvetica;font-size:8px;color:rgb(%s);">%s</div>
            </div>',
            self::esc($tenantName),
            implode(',', self::MUTED),
            self::esc($caption)
        );
    }

    private function render(string $html): string
    {
        $this->mpdf->SetHTMLHeader($this->headerHtml());
        $this->mpdf->SetHTMLFooter($this->footerHtml());
        $this->mpdf->WriteHTML($html);
        return $this->mpdf->Output('', 'S');
    }

    // =================================================================
    // Tax invoice — Rule 46 of the CGST Rules
    // =================================================================
    public static function taxInvoice(array $order, array $items, array $invoice, array $tenant, array $retailer, ?array $address): string
    {
        require_once dirname(__DIR__, 2) . '/vendor/mpdf_staging/vendor/autoload.php';

        $pdf = new self();
        $pdf->configure('Tax Invoice', $tenant, true, (string) $invoice['invoice_number']);

        $interState = (int) $invoice['is_inter_state'] === 1;

        // ---- The two parties -----------------------------------------
        $billedTo = array_values(array_filter([
            ['', (string) ($retailer['shop_name'] ?? '')],
            ['', (string) ($address['address_line1'] ?? '')],
            ['', trim(((string) ($address['city'] ?? '')) . ' ' . ((string) ($address['pincode'] ?? '')))],
            ['GSTIN', ($retailer['gstin'] ?? '') !== '' ? (string) $retailer['gstin'] : 'Unregistered'],
        ], static fn (array $r): bool => trim($r[1]) !== ''));

        $invoiceDetails = [
            ['Invoice no', (string) $invoice['invoice_number']],
            ['Date', date('d M Y', strtotime((string) $invoice['invoice_date']))],
            ['Order no', (string) $order['order_number']],
            ['Place of supply', (string) ($invoice['place_of_supply'] ?? '-')],
        ];

        // ---- Lines ---------------------------------------------------
        $columns = $interState
            ? [['#', 8, 'C'], ['Description', 62], ['HSN', 18, 'C'], ['Qty', 14, 'R'], ['Rate', 22, 'R'],
               ['Taxable', 24, 'R'], ['IGST', 20, 'R'], ['Amount', 18, 'R']]
            : [['#', 8, 'C'], ['Description', 54], ['HSN', 16, 'C'], ['Qty', 13, 'R'], ['Rate', 20, 'R'],
               ['Taxable', 23, 'R'], ['CGST', 17, 'R'], ['SGST', 17, 'R'], ['Amount', 18, 'R']];

        $tableRows = $pdf->tableHeadHtml($columns);
        $hsnSummary = [];

        foreach ($items as $index => $item) {
            $taxAmount = $interState
                ? (string) $item['igst_amount']
                : Money::add((string) $item['cgst_amount'], (string) $item['sgst_amount']);

            $values = [
                (string) ($index + 1),
                mb_substr((string) $item['product_name'], 0, $interState ? 37 : 32),
                (string) ($item['hsn_code'] ?? '-'),
                self::qty((string) $item['quantity']),
                $pdf->money((string) $item['unit_price']),
                $pdf->money((string) $item['taxable_amount']),
            ];

            if ($interState) {
                $values[] = $pdf->money((string) $item['igst_amount']);
            } else {
                $values[] = $pdf->money((string) $item['cgst_amount']);
                $values[] = $pdf->money((string) $item['sgst_amount']);
            }

            $values[] = $pdf->money((string) $item['line_total']);
            $tableRows .= $pdf->tableRowHtml($columns, $values, $index);

            $hsn = (string) ($item['hsn_code'] ?? '-');
            $hsnSummary[$hsn] ??= ['taxable' => '0', 'tax' => '0', 'rate' => (string) $item['tax_rate']];
            $hsnSummary[$hsn]['taxable'] = Money::add($hsnSummary[$hsn]['taxable'], (string) $item['taxable_amount']);
            $hsnSummary[$hsn]['tax'] = Money::add($hsnSummary[$hsn]['tax'], $taxAmount);
        }

        $tableHtml = '<table style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</table>';

        // ---- Totals --------------------------------------------------
        $totalRows = [['Taxable value', 'Rs. ' . $pdf->money((string) $order['taxable_amount'])]];

        if ($interState) {
            $totalRows[] = ['IGST', 'Rs. ' . $pdf->money((string) $order['igst_amount'])];
        } else {
            $totalRows[] = ['CGST', 'Rs. ' . $pdf->money((string) $order['cgst_amount'])];
            $totalRows[] = ['SGST', 'Rs. ' . $pdf->money((string) $order['sgst_amount'])];
        }

        if (Money::compare((string) $order['cess_amount'], '0') > 0) {
            $totalRows[] = ['Cess', 'Rs. ' . $pdf->money((string) $order['cess_amount'])];
        }
        if (Money::compare((string) $order['round_off'], '0') !== 0) {
            $totalRows[] = ['Round off', 'Rs. ' . $pdf->money((string) $order['round_off'])];
        }

        // ---- HSN summary ---------------------------------------------
        $hsnColumns = [['HSN / SAC', 48], ['Rate', 26, 'R'], ['Taxable value', 56, 'R'], ['Tax amount', 56, 'R']];
        $hsnRows = $pdf->tableHeadHtml($hsnColumns);
        $i = 0;
        foreach ($hsnSummary as $hsn => $row) {
            $hsnRows .= $pdf->tableRowHtml($hsnColumns, [
                (string) $hsn,
                self::qty($row['rate']) . '%',
                $pdf->money($row['taxable']),
                $pdf->money($row['tax']),
            ], $i++, 5.6);
        }
        $hsnTable = '<table style="border-collapse:collapse;margin-top:6px;">' . $hsnRows . '</table>';

        // ---- Assemble full document ----------------------------------
        $html = '<div style="font-family:lohit;font-size:9px;">';
        $html .= $pdf->headerHtml();
        $html .= '<div style="margin-top:8px;">';

        // Two panels side by side
        $half = (self::CONTENT_W - 6) / 2;
        $html .= '<table width="100%" style="border-collapse:collapse;">
                    <tr>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Billed to', $billedTo);
        $html .= '</td>
                        <td width="6"></td>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Invoice details', $invoiceDetails);
        $html .= '</td>
                    </tr>
                </table>';

        $html .= $tableHtml;
        $html .= $pdf->totalsHtml($totalRows, 'Total payable', $pdf->money((string) $order['total_amount']));
        $html .= $pdf->noteHtml('Amount in words', Gst::amountInWords((string) $order['total_amount']));

        $html .= '<div style="margin-top:6px;font-family:helvetica;font-size:7.8px;font-weight:bold;color:rgb(' . implode(',', self::BRAND) . ');">HSN / SAC SUMMARY</div>';
        $html .= $hsnTable;
        $html .= $pdf->signatureHtml((string) ($tenant['name'] ?? ''));
        $html .= '</div>';
        $html .= $pdf->footerHtml();
        $html .= '</div>';

        return $pdf->render($html);
    }

    // =================================================================
    // Purchase order
    // =================================================================
    public static function purchaseOrder(array $order, array $items, array $tenant, array $retailer, ?array $address): string
    {
        require_once dirname(__DIR__, 2) . '/vendor/mpdf_staging/vendor/autoload.php';

        $pdf = new self();
        $pdf->configure('Purchase Order', $tenant, true, (string) $order['order_number']);

        $deliverTo = array_values(array_filter([
            ['', (string) ($retailer['shop_name'] ?? '')],
            ['', (string) ($address['address_line1'] ?? '')],
            ['', trim(((string) ($address['city'] ?? '')) . ' ' . ((string) ($address['pincode'] ?? '')))],
            ['Phone', (string) ($retailer['phone'] ?? '-')],
        ], static fn (array $r): bool => trim($r[1]) !== ''));

        $orderDetails = [
            ['Order no', (string) $order['order_number']],
            ['Date', date('d M Y', strtotime((string) $order['order_date']))],
            ['Status', OrderStatus::label((string) $order['status'])],
            ['Total weight', self::qty((string) $order['total_weight_kg']) . ' KG'],
        ];

        $columns = [['#', 10, 'C'], ['Description', 74], ['SKU', 30], ['Qty', 20, 'R'], ['Rate', 24, 'R'], ['Amount', 28, 'R']];
        $tableRows = $pdf->tableHeadHtml($columns);

        foreach ($items as $index => $item) {
            $tableRows .= $pdf->tableRowHtml($columns, [
                (string) ($index + 1),
                mb_substr((string) $item['product_name'], 0, 44),
                (string) $item['sku'],
                self::qty((string) $item['quantity']),
                $pdf->money((string) $item['unit_price']),
                $pdf->money((string) $item['line_total']),
            ], $index);
        }

        $tableHtml = '<table style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</table>';

        $html = '<div style="font-family:lohit;font-size:9px;">';
        $html .= $pdf->headerHtml();
        $html .= '<div style="margin-top:8px;">';

        $half = (self::CONTENT_W - 6) / 2;
        $html .= '<table width="100%" style="border-collapse:collapse;">
                    <tr>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Deliver to', $deliverTo);
        $html .= '</td>
                        <td width="6"></td>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Order details', $orderDetails);
        $html .= '</td>
                    </tr>
                </table>';

        $html .= $tableHtml;
        $html .= $pdf->totalsHtml(
            [['Line items', (string) count($items)], ['Total weight', self::qty((string) $order['total_weight_kg']) . ' KG']],
            'Order value',
            $pdf->money((string) $order['total_amount'])
        );
        $html .= $pdf->signatureHtml((string) ($tenant['name'] ?? ''));
        $html .= '</div>';
        $html .= $pdf->footerHtml();
        $html .= '</div>';

        return $pdf->render($html);
    }

    // =================================================================
    // Delivery challan — deliberately without pricing
    // =================================================================
    public static function deliveryChallan(array $order, array $items, array $tenant, array $retailer, ?array $address): string
    {
        require_once dirname(__DIR__, 2) . '/vendor/mpdf_staging/vendor/autoload.php';

        $pdf = new self();
        $pdf->configure('Delivery Challan', $tenant, false, (string) $order['order_number']);

        $deliverTo = array_values(array_filter([
            ['', (string) ($retailer['shop_name'] ?? '')],
            ['', (string) ($address['address_line1'] ?? '')],
            ['', trim(((string) ($address['city'] ?? '')) . ' ' . ((string) ($address['pincode'] ?? '')))],
            ['Phone', (string) ($retailer['phone'] ?? '-')],
        ], static fn (array $r): bool => trim($r[1]) !== ''));

        $challanDetails = [
            ['Order no', (string) $order['order_number']],
            ['Date', date('d M Y')],
            ['Total quantity', self::qty((string) $order['total_quantity'])],
            ['Total weight', self::qty((string) $order['total_weight_kg']) . ' KG'],
        ];

        $columns = [['#', 12, 'C'], ['Description', 86], ['SKU', 36], ['Qty', 26, 'R'], ['Weight (KG)', 26, 'R']];
        $tableRows = $pdf->tableHeadHtml($columns);

        foreach ($items as $index => $item) {
            $tableRows .= $pdf->tableRowHtml($columns, [
                (string) ($index + 1),
                mb_substr((string) $item['product_name'], 0, 52),
                (string) $item['sku'],
                self::qty((string) $item['quantity']),
                self::qty((string) $item['weight_kg']),
            ], $index);
        }

        // Totals row
        $tableRows .= sprintf(
            '<tr style="background:rgb(%s);"><td colspan="2" style="text-align:right;font-family:helvetica;font-size:8.5px;font-weight:bold;color:rgb(%s);">TOTAL</td>
             <td align="right"><span style="font-family:lohit;font-size:8.5px;font-weight:bold;color:rgb(%s);">%s</span></td>
             <td align="right"><span style="font-family:lohit;font-size:8.5px;font-weight:bold;color:rgb(%s);">%s</span></td></tr>',
            implode(',', self::PANEL),
            implode(',', self::INK),
            implode(',', self::INK),
            self::esc(self::qty((string) $order['total_quantity'])),
            implode(',', self::INK),
            self::esc(self::qty((string) $order['total_weight_kg']))
        );

        $tableHtml = '<table style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</table>';

        $html = '<div style="font-family:lohit;font-size:9px;">';
        $html .= $pdf->headerHtml();
        $html .= '<div style="margin-top:8px;">';

        $half = (self::CONTENT_W - 6) / 2;
        $html .= '<table width="100%" style="border-collapse:collapse;">
                    <tr>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Deliver to', $deliverTo);
        $html .= '</td>
                        <td width="6"></td>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Challan details', $challanDetails);
        $html .= '</td>
                    </tr>
                </table>';

        $html .= $tableHtml;

        // Receipt block
        $html .= '<div style="margin-top:16px;"><table width="100%" style="border-collapse:collapse;">
                    <tr>';
        foreach ([
            ['Received in good condition', 'Signature / Stamp'],
            ['For ' . ($tenant['name'] ?? ''), 'Authorised signatory'],
        ] as [$title, $caption]) {
            $html .= sprintf(
                '<td width="50%%" style="border:0.2mm solid rgb(%s);padding:6px;">
                    <div style="font-family:lohit;font-size:8.5px;font-weight:bold;color:rgb(%s);">%s</div>
                    <div style="font-family:helvetica;font-size:7.5px;color:rgb(%s);">%s</div>
                </td>',
                implode(',', self::HAIRLINE),
                implode(',', self::INK),
                self::esc($title),
                implode(',', self::MUTED),
                self::esc($caption)
            );
        }
        $html .= '</tr></table></div>';

        $html .= '</div>';
        $html .= $pdf->footerHtml();
        $html .= '</div>';

        return $pdf->render($html);
    }
}
