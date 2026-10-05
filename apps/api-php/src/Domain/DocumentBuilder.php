<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\Gst;
use App\Support\Money;

/**
 * Printable documents: tax invoice, purchase order, delivery challan.
 *
 * Built on mPDF 8.3.1 (vendored at vendor/mpdf_staging). mPDF's Unicode support
 * and the Hind font (with useOTL enabled for OpenType GSUB shaping) render
 * Hindi / Marathi / Devanagari product names correctly, conjuncts included —
 * the legacy FPDF version with WinAnsi encoding rendered them as "????", and
 * the original Lohit-Devanagari font this was first migrated to lacked a
 * ligature rule for common conjuncts (e.g. ग्र), leaving a detached mark
 * instead of a fused half-form.
 *
 * UTF-8 end-to-end: no iconv transliteration to windows-1252.
 *
 * Documents are generated on demand and streamed, never stored: a corrected
 * address is reflected the next time the document is printed, and there is no
 * file to keep in sync or clean up.
 *
 * ---------------------------------------------------------------------------
 * ON THE LAYOUT
 *
 * These are the only part of the system a customer ever holds, so they are
 * built from a small set of shared pieces — a header, panels, one table
 * style, one totals block — rather than each document inventing its own.
 *
 * A5 portrait, black-on-white, blue used only as an accent (document title,
 * section-heading labels, a thin divider rule) — never as a filled block.
 * Printed on a small phone-adjacent page held in the hand or pinned to a
 * crate, a solid colour masthead or a filled totals box reads as decoration;
 * a reader scanning for the number they need reads black text on white
 * fastest, in colour or in a photocopier's grayscale alike. The palette is
 * the application's own accent blue, so a printed document and the screen it
 * came from still read as the same product — just resting on white, not
 * inside it.
 *
 * ---------------------------------------------------------------------------
 * ON THE CUTOVER
 *
 * The class name, namespace, method names, and method signatures are unchanged
 * from the FPDF version. DocumentController calls DocumentBuilder::purchaseOrder()
 * etc. exactly as before. Only the underlying rendering engine changed.
 *
 * The public API:
 *   - DocumentBuilder::taxInvoice($order, $items, $invoice, $tenant, $retailer, $address, $legacyNote = null): string
 *   - DocumentBuilder::purchaseOrder($order, $items, $tenant, $retailer, $address): string
 *   - DocumentBuilder::deliveryChallan($order, $items, $tenant, $retailer, $address): string
 *   - DocumentBuilder::creditNote($creditNote, $items, $tenant, $retailer, $address, $legacyNote = null): string
 *
 * $legacyNote (document history, 2026-09-22) — set only by DocumentController, only when the seller snapshot
 * behind this reprint is a LEGACY_BASELINE_CAPTURED row; printed as its own line in the footer. See
 * DocumentController::legacyNote() and DocumentSellerSnapshot::captureLegacyBaseline()'s own docblocks.
 *
 * Every field required by Rule 46 of the CGST Rules is still present. The
 * styling moved to HTML/CSS; the content did not.
 */
final class DocumentBuilder
{
    /*
     * Restrained print palette: black text, white page, one blue accent.
     * BRAND matches the application's current button/link blue (index.css
     * --primary: 205 85% 42%) so the accent is the same colour on screen and
     * on paper. Nothing here fills a block with it — see the "ON THE LAYOUT"
     * note above.
     */
    private const BRAND = [16, 122, 198];       // accent — title, headings, thin rules only
    private const INK = [0, 0, 0];              // primary text — true black
    private const MUTED = [51, 51, 51];         // secondary text — #333333, never lighter
    private const HAIRLINE = [189, 189, 189];   // table/panel borders — #BDBDBD
    private const ZEBRA = [247, 247, 247];      // alternating row tint — a whisper, not a fill

    private const PAGE_W = 148.0;               // A5 portrait
    private const MARGIN = 9.0;
    private const CONTENT_W = self::PAGE_W - (self::MARGIN * 2);   // 130mm

    private \Mpdf\Mpdf $mpdf;
    private string $mpdfBase;
    private string $documentTitle = '';
    private string $documentSubtitle = '';
    private array $tenant = [];
    private bool $showPricing = true;
    // Document history (2026-09-22) — set only for a reprint whose seller snapshot is a LEGACY_BASELINE_CAPTURED
    // row (DocumentController::legacyNote()); null for every other document (nothing to disclose).
    private ?string $legacyNote = null;

    /**
     * UTF-8-safe HTML escape — replaces the old clean() which used
     * iconv('UTF-8','windows-1252//TRANSLIT') and mangled Devanagari into ????.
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

    /**
     * Most catalogue rows still have sku === product_name (a data-entry gap,
     * not a print bug), so the SKU column only earns its space when it says
     * something the name column did not already say.
     */
    private static function skuLabel(array $item): string
    {
        $sku = (string) ($item['sku'] ?? '');

        return $sku !== '' && $sku !== (string) $item['product_name'] ? $sku : '';
    }

    /**
     * Ensures the mPDF autoloader is loaded. Called from each static method.
     */
    private static function bootMpdf(): void
    {
        $autoloadPath = dirname(__DIR__, 2) . '/vendor/mpdf_staging/vendor/autoload.php';
        if (!class_exists(\Mpdf\Mpdf::class) && is_readable($autoloadPath)) {
            require_once $autoloadPath;
        }
    }

    private function __construct()
    {
        self::bootMpdf();

        $this->mpdfBase = dirname(__DIR__, 2) . '/vendor/mpdf_staging';

        $this->mpdf = new \Mpdf\Mpdf([
            // True mPDF A5 page format — not an A4 document scaled down.
            'format' => 'A5',
            'orientation' => 'P',
            // Left/right/top/bottom are the client-specified ~9mm content
            // margins. margin_header/margin_footer sit inside margin_top/
            // margin_bottom respectively (mPDF repeats SetHTMLHeader() and
            // SetHTMLFooter() content within that band on every page) — sized
            // for the new compact two-line header and single-line footer,
            // never the old tall coloured masthead this replaces.
            'margin_left' => self::MARGIN,
            'margin_right' => self::MARGIN,
            'margin_top' => 24,
            'margin_bottom' => 16,
            'margin_header' => 6,
            'margin_footer' => 8,
            'fontdata' => [
                'devanagari' => [
                    'R' => 'Hind-Regular.ttf',
                    'B' => 'Hind-Bold.ttf',
                    // Lohit-Devanagari has no ligature rule for several common
                    // conjuncts (e.g. ग्र) — mPDF drew the bare virama/subjoined
                    // mark instead of a fused half-form. Hind's GSUB table
                    // covers these correctly; useOTL is what actually applies it.
                    'useOTL' => 0xFF,
                ],
            ],
            'fontDir' => [$this->mpdfBase . '/ttfonts'],
            'default_font' => 'devanagari',
            'tempDir' => $this->mpdfBase . '/tmp',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $this->mpdf->SetDisplayMode('default');
    }

    public function configure(string $title, array $tenant, bool $showPricing = true, string $subtitle = '', ?string $legacyNote = null): void
    {
        $this->documentTitle = $title;
        $this->documentSubtitle = $subtitle;
        $this->tenant = $tenant;
        $this->showPricing = $showPricing;
        $this->legacyNote = $legacyNote;
    }

    // -----------------------------------------------------------------
    // HTML rendering helpers
    // -----------------------------------------------------------------

    /**
     * White header, black company name, blue document title — the title is
     * the largest text on the page (16-18pt) because it is the one thing a
     * reader needs before anything else ("is this the invoice or the
     * challan"); the company name identifies the sender at a smaller,
     * secondary size. A single thin blue rule replaces the old solid-fill
     * masthead bar as the only colour in the whole header.
     */
    private function headerHtml(): string
    {
        $brandRgb = implode(',', self::BRAND);
        $mutedRgb = implode(',', self::MUTED);

        $addressParts = array_filter([
            $this->tenant['address_line1'] ?? null,
            $this->tenant['address_line2'] ?? null,
            $this->tenant['city'] ?? null,
            $this->tenant['pincode'] ?? null,
        ]);

        $identity = array_filter([
            ($this->tenant['gstin'] ?? '') !== '' ? 'GSTIN ' . $this->tenant['gstin'] : null,
            ($this->tenant['phone'] ?? '') !== '' ? 'Phone ' . $this->tenant['phone'] : null,
        ]);

        $addressHtml = $addressParts !== []
            ? '<div style="font-family:helvetica;font-size:9px;color:rgb(' . $mutedRgb . ');margin-top:2px;">' . self::esc(implode(', ', $addressParts)) . '</div>'
            : '';

        $identityHtml = $identity !== []
            ? '<div style="font-family:helvetica;font-size:9px;color:rgb(' . $mutedRgb . ');margin-top:2px;">' . self::esc(implode('   ·   ', $identity)) . '</div>'
            : '';

        // Phase 8 — company logo (uploaded through the approved uploader) and, when it
        // differs from the printed company name, the legal name.
        //
        // Document history (2026-09-22): for an invoice/credit note, $this->tenant is normally a FROZEN
        // seller snapshot (DocumentSellerSnapshot::find()), not the live tenants row — `logo_data_uri` is
        // then already the exact, pre-rendered content captured at issuance, used verbatim, never re-derived
        // from a path (see DocumentSellerSnapshot's own docblock for why a path alone is not "immutable").
        // The purchase order and delivery challan (and any invoice/credit note issued before this table
        // existed, with no snapshot row) pass the LIVE tenant row instead — no `logo_data_uri` key at all —
        // so this falls back to the original, unchanged behaviour: derive it from `logo_url` at render time.
        $logoUri = array_key_exists('logo_data_uri', $this->tenant)
            ? $this->tenant['logo_data_uri']
            : \App\Support\CompanyLogo::dataUri($this->tenant['logo_url'] ?? null);
        $logoCell = $logoUri !== null
            ? '<td style="width:26mm;vertical-align:top;padding-right:3mm;"><img src="' . $logoUri . '" style="height:14mm;"></td>'
            : '';
        $legalName = trim((string) ($this->tenant['legal_name'] ?? ''));
        $legalHtml = ($legalName !== '' && strcasecmp($legalName, trim((string) ($this->tenant['name'] ?? ''))) !== 0)
            ? '<div style="font-family:helvetica;font-size:9px;color:rgb(' . $mutedRgb . ');margin-top:2px;">Legal name: ' . self::esc($legalName) . '</div>'
            : '';

        $subtitleHtml = $this->documentSubtitle !== ''
            ? '<div style="font-family:devanagari;font-size:9px;color:rgb(' . $mutedRgb . ');text-align:right;margin-top:3px;">' . self::esc($this->documentSubtitle) . '</div>'
            : '';

        return sprintf(
            '<div style="margin:0;padding:0;">
                <table width="100%%" style="border-collapse:collapse;">
                    <tr>
                        %s
                        <td style="color:rgb(0,0,0);vertical-align:top;">
                            <span style="font-family:helvetica;font-size:13px;font-weight:bold;">%s</span>
                            %s
                            %s
                            %s
                        </td>
                        <td style="text-align:right;vertical-align:top;">
                            <span style="font-family:helvetica;font-size:17px;font-weight:bold;color:rgb(%s);">%s</span>
                            %s
                        </td>
                    </tr>
                </table>
                <div style="border-top:0.5mm solid rgb(%s);margin-top:6px;margin-bottom:8px;"></div>
            </div>',
            $logoCell,
            self::esc($this->tenant['name'] ?? ''),
            $legalHtml,
            $addressHtml,
            $identityHtml,
            $brandRgb,
            strtoupper($this->documentTitle),
            $subtitleHtml,
            $brandRgb
        );
    }

    private function footerHtml(): string
    {
        // Document history (2026-09-22) — a reconstructed-legacy reprint says so, in its own line, ABOVE the
        // ordinary computer-generated-document line, never silently folded into it.
        $legacyHtml = $this->legacyNote !== null
            ? '<div style="margin-bottom:2px;">' . self::esc($this->legacyNote) . '</div>'
            : '';

        return sprintf(
            '<div style="margin-top:10px;border-top:0.2mm solid rgb(%s);padding-top:3px;font-family:helvetica;font-size:8.5px;color:rgb(%s);">
                %s
                <table width="100%%" style="border-collapse:collapse;">
                    <tr>
                        <td width="50%%">Computer-generated document.</td>
                        <td width="50%%" style="text-align:right;">Page {PAGENO} of {nbpg}</td>
                    </tr>
                </table>
            </div>',
            implode(',', self::HAIRLINE),
            implode(',', self::MUTED),
            $legacyHtml
        );
    }

    /**
     * Plain white panel — a thin grey border stands in for the old tinted
     * fill. The heading is the one blue text element besides the document
     * title; every value in the body is black.
     */
    private function panelHtml(string $title, array $rows): string
    {
        $html = sprintf(
            '<table width="100%%" style="border-collapse:collapse;border:0.2mm solid rgb(%s);margin-bottom:4px;">
                <tr><td style="padding:5px 8px 4px 8px;">
                    <span style="font-family:helvetica;font-size:9.5px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>',
            implode(',', self::HAIRLINE),
            implode(',', self::BRAND),
            strtoupper(self::esc($title))
        );

        foreach ($rows as [$label, $value]) {
            if ($label === '') {
                $html .= sprintf(
                    '<tr><td style="padding:1px 8px;"><span style="font-family:devanagari;font-size:10px;font-weight:bold;color:rgb(%s);">%s</span></td></tr>',
                    implode(',', self::INK),
                    self::esc($value)
                );
            } else {
                $html .= sprintf(
                    '<tr><td style="padding:1px 8px;">
                        <span style="font-family:helvetica;font-size:9px;color:rgb(%s);">%s: </span>
                        <span style="font-family:devanagari;font-size:10px;font-weight:bold;color:rgb(%s);">%s</span>
                    </td></tr>',
                    implode(',', self::MUTED),
                    self::esc($label),
                    implode(',', self::INK),
                    self::esc($value)
                );
            }
        }

        $html .= '<tr><td style="padding-bottom:2px;"></td></tr></table>';
        return $html;
    }

    /**
     * A <thead> — not a plain <tr> prepended to the body — so mPDF repeats
     * the header row on every page a long table spans. The old markup had no
     * <thead> at all, so a table that ran past one page lost its column
     * labels on every page after the first.
     *
     * @param array<int,array{0:string,1:float,2?:string}> $columns
     */
    private function tableHeadHtml(array $columns, float $fontSize = 9.0): string
    {
        $cells = '';
        foreach ($columns as $column) {
            $align = $column[2] ?? 'L';
            $alignMap = ['L' => 'left', 'R' => 'right', 'C' => 'center'];
            $cells .= sprintf(
                '<td style="text-align:%s;padding:3px 2px;"><span style="font-family:helvetica;font-size:%.1fpx;font-weight:bold;color:rgb(%s);">%s</span></td>',
                $alignMap[$align],
                $fontSize,
                implode(',', self::INK),
                strtoupper(self::esc($column[0]))
            );
        }
        return sprintf(
            '<thead><tr style="border-bottom:0.5mm solid rgb(%s);">%s</tr></thead><tbody>',
            implode(',', self::BRAND),
            $cells
        );
    }

    /**
     * @param array<int,array{0:string,1:float,2?:string}> $columns
     * @param array<int,string> $values
     */
    private function tableRowHtml(array $columns, array $values, int $index, float $fontSize = 10.0): string
    {
        $bgStyle = $index % 2 === 1 ? sprintf(' style="background:rgb(%s);"', implode(',', self::ZEBRA)) : '';
        $cells = '';
        foreach ($columns as $i => $column) {
            $align = $column[2] ?? 'L';
            $alignMap = ['L' => 'left', 'R' => 'right', 'C' => 'center'];
            $cells .= sprintf(
                '<td align="%s" style="padding:4px 2px;border-bottom:0.15mm solid rgb(%s);"><span style="font-family:devanagari;font-size:%.1fpx;color:rgb(%s);">%s</span></td>',
                $alignMap[$align],
                implode(',', self::HAIRLINE),
                $fontSize,
                implode(',', self::INK),
                self::esc($values[$i] ?? '')
            );
        }
        return sprintf('<tr%s>%s</tr>', $bgStyle, $cells);
    }

    /**
     * White, bordered, no filled blocks. The grand total is the largest,
     * boldest figure in the whole document, set off by a top border rather
     * than a coloured box — the "minimal blue accent" the print spec asks
     * for is the border itself, not a background.
     */
    private function totalsHtml(array $rows, string $grandLabel, string $grandValue): string
    {
        $html = '';
        foreach ($rows as [$label, $value]) {
            $html .= sprintf(
                '<tr><td style="text-align:right;padding:2px 4px;">
                    <span style="font-family:helvetica;font-size:10px;color:rgb(%s);">%s</span>
                </td><td style="text-align:right;padding:2px 4px;">
                    <span style="font-family:devanagari;font-size:10px;color:rgb(%s);">%s</span>
                </td></tr>',
                implode(',', self::MUTED),
                self::esc($label),
                implode(',', self::INK),
                self::esc($value)
            );
        }

        $html .= sprintf(
            '<tr><td style="text-align:right;padding:5px 4px 2px 4px;border-top:0.5mm solid rgb(%s);">
                <span style="font-family:helvetica;font-size:11px;font-weight:bold;color:rgb(%s);">%s</span>
            </td><td style="text-align:right;padding:5px 4px 2px 4px;border-top:0.5mm solid rgb(%s);">
                <span style="font-family:devanagari;font-size:13px;font-weight:bold;color:rgb(%s);">Rs. %s</span>
            </td></tr>',
            implode(',', self::BRAND),
            implode(',', self::INK),
            strtoupper(self::esc($grandLabel)),
            implode(',', self::BRAND),
            implode(',', self::INK),
            self::esc($grandValue)
        );

        return sprintf(
            '<table width="100%%" style="border-collapse:collapse;margin-top:6px;">%s</table>',
            $html
        );
    }

    private function noteHtml(string $label, string $body): string
    {
        return sprintf(
            '<table width="100%%" style="border-collapse:collapse;border:0.2mm solid rgb(%s);margin-top:8px;">
                <tr><td style="padding:3px 8px 1px 8px;">
                    <span style="font-family:helvetica;font-size:8.5px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>
                <tr><td style="padding:0 8px 3px 8px;">
                    <span style="font-family:devanagari;font-size:10px;font-weight:bold;color:rgb(%s);">%s</span>
                </td></tr>
            </table>',
            implode(',', self::HAIRLINE),
            implode(',', self::BRAND),
            strtoupper(self::esc($label)),
            implode(',', self::INK),
            self::esc($body)
        );
    }

    private function signatureHtml(string $tenantName): string
    {
        return sprintf(
            '<div style="margin-top:16px;text-align:right;">
                <div style="font-family:devanagari;font-size:9.5px;font-weight:bold;color:rgb(%s);">For %s</div>
                <div style="font-family:helvetica;font-size:8.5px;color:rgb(%s);margin-top:14px;">Authorised signatory</div>
            </div>',
            implode(',', self::INK),
            self::esc($tenantName),
            implode(',', self::MUTED)
        );
    }

    /**
     * headerHtml()/footerHtml() belong ONLY here, via mPDF's own running
     * header/footer mechanism — it already repeats them on every page,
     * page 1 included (verified by rendering a 3-page sample and checking
     * each page). A previous version of this method's callers also
     * concatenated headerHtml() into the body $html, which rendered the
     * whole header block twice, stacked, on every page — a real bug, not a
     * stylistic choice; do not reintroduce it.
     */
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
    public static function taxInvoice(array $order, array $items, array $invoice, array $tenant, array $retailer, ?array $address, ?string $legacyNote = null): string
    {
        self::bootMpdf();

        $pdf = new self();
        $pdf->configure('Tax Invoice', $tenant, true, (string) $invoice['invoice_number'], $legacyNote);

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
            // business_date: the India date frozen at issue (InvoiceIssueSnapshot). Absent only on legacy
            // invoices, which keep the date they have always printed.
            ['Date', date('d M Y', strtotime((string) ($invoice['business_date'] ?? $invoice['invoice_date'])))],
            ['Salesperson', (string) ($order['executive_name'] ?? '-')],
            ['Order no', (string) $order['order_number']],
            ['Place of supply', (string) ($invoice['place_of_supply'] ?? '-')],
        ];

        // ---- Lines ---------------------------------------------------
        // 8 columns either way now (previously 9 for the intra-state case):
        // CGST and SGST — always equal halves of one combined local-tax rate
        // — collapse into one "GST" column here, matching the single IGST
        // column the inter-state layout already used. Nothing about the tax
        // itself changes: the split is still the authoritative CGST/SGST
        // split from order/order_item, still shown per HSN rate in the
        // summary table below — this only removes a duplicate half-column
        // from the already-narrower A5 line-item table. Description keeps
        // the largest share of the row on both variants; product names wrap
        // instead of being cut off.
        $columns = $interState
            ? [['#', 7, 'C'], ['Description', 42], ['HSN', 14, 'C'], ['Qty', 12, 'R'], ['Rate', 14, 'R'],
               ['Taxable', 15, 'R'], ['IGST', 13, 'R'], ['Amount', 13, 'R']]
            : [['#', 7, 'C'], ['Description', 42], ['HSN', 14, 'C'], ['Qty', 12, 'R'], ['Rate', 14, 'R'],
               ['Taxable', 15, 'R'], ['GST', 13, 'R'], ['Amount', 13, 'R']];

        $tableRows = $pdf->tableHeadHtml($columns, 8.5);
        $hsnSummary = [];

        foreach ($items as $index => $item) {
            $taxAmount = $interState
                ? (string) $item['igst_amount']
                : Money::add((string) $item['cgst_amount'], (string) $item['sgst_amount']);

            $values = [
                (string) ($index + 1),
                (string) $item['product_name'],
                (string) ($item['hsn_code'] ?? '-'),
                self::qty((string) $item['quantity']),
                $pdf->money((string) $item['unit_price']),
                $pdf->money((string) $item['taxable_amount']),
                $pdf->money($taxAmount),
                $pdf->money((string) $item['line_total']),
            ];
            $tableRows .= $pdf->tableRowHtml($columns, $values, $index, 9.5);

            // HSN/SAC summary is required content, so it is accumulated as the
            // lines are drawn rather than re-queried.
            $hsn = (string) ($item['hsn_code'] ?? '-');
            $hsnSummary[$hsn] ??= ['taxable' => '0', 'tax' => '0', 'rate' => (string) $item['tax_rate']];
            $hsnSummary[$hsn]['taxable'] = Money::add($hsnSummary[$hsn]['taxable'], (string) $item['taxable_amount']);
            $hsnSummary[$hsn]['tax'] = Money::add($hsnSummary[$hsn]['tax'], $taxAmount);
        }

        $tableHtml = '<table width="100%" style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</tbody></table>';

        // ---- Totals --------------------------------------------------
        // Deliberately $invoice[...], not $order[...]: $invoice is the frozen
        // snapshot written once by OrderService::raiseInvoice() at dispatch
        // time (see invoices.subtotal/taxable_amount/.../total_amount in the
        // schema); $order is the LIVE, mutable orders row, reloaded fresh on
        // every request. Reading $order here would mean a historical
        // correction to orders.total_amount changes what an
        // already-issued invoice number displays the next time someone
        // reprints it — the exact risk this switch exists to close off. The
        // Approved Bill (purchaseOrder() below) intentionally keeps reading
        // $order — there is no invoice document to keep faithful to, and an
        // admin reprinting it after a correction should see the corrected
        // figure.
        $totalRows = [['Taxable value', 'Rs. ' . $pdf->money((string) $invoice['taxable_amount'])]];

        if ($interState) {
            $totalRows[] = ['IGST', 'Rs. ' . $pdf->money((string) $invoice['igst_amount'])];
        } else {
            $totalRows[] = ['CGST', 'Rs. ' . $pdf->money((string) $invoice['cgst_amount'])];
            $totalRows[] = ['SGST', 'Rs. ' . $pdf->money((string) $invoice['sgst_amount'])];
        }

        if (Money::compare((string) $invoice['cess_amount'], '0') > 0) {
            $totalRows[] = ['Cess', 'Rs. ' . $pdf->money((string) $invoice['cess_amount'])];
        }
        if (Money::compare((string) $invoice['round_off'], '0') !== 0) {
            $totalRows[] = ['Round off', 'Rs. ' . $pdf->money((string) $invoice['round_off'])];
        }

        // ---- HSN summary ---------------------------------------------
        $hsnColumns = [['HSN / SAC', 28], ['Rate', 20, 'R'], ['Taxable value', 40, 'R'], ['Tax amount', 42, 'R']];
        $hsnRows = $pdf->tableHeadHtml($hsnColumns);
        $i = 0;
        foreach ($hsnSummary as $hsn => $row) {
            $hsnRows .= $pdf->tableRowHtml($hsnColumns, [
                (string) $hsn,
                self::qty($row['rate']) . '%',
                $pdf->money($row['taxable']),
                $pdf->money($row['tax']),
            ], $i++, 9.5);
        }
        $hsnTable = '<table width="100%" style="border-collapse:collapse;margin-top:6px;">' . $hsnRows . '</tbody></table>';

        // ---- Assemble full document ----------------------------------
        $html = '<div style="font-family:devanagari;font-size:10.5px;">';
        $html .= '<div>';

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
        $html .= $pdf->totalsHtml($totalRows, 'Total payable', $pdf->money((string) $invoice['total_amount']));
        $html .= $pdf->noteHtml('Amount in words', Gst::amountInWords((string) $invoice['total_amount']));

        $html .= '<div style="margin-top:8px;font-family:helvetica;font-size:9.5px;font-weight:bold;color:rgb(' . implode(',', self::BRAND) . ');">HSN / SAC SUMMARY</div>';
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
        self::bootMpdf();

        $pdf = new self();
        $pdf->configure('Approved Bill', $tenant, true, (string) $order['order_number']);

        $deliverTo = array_values(array_filter([
            ['', (string) ($retailer['shop_name'] ?? '')],
            ['', (string) ($address['address_line1'] ?? '')],
            ['', trim(((string) ($address['city'] ?? '')) . ' ' . ((string) ($address['pincode'] ?? '')))],
            ['Phone', (string) ($retailer['phone'] ?? '-')],
        ], static fn (array $r): bool => trim($r[1]) !== ''));

        $orderDetails = [
            ['Order no', (string) $order['order_number']],
            ['Date', date('d M Y', strtotime((string) $order['order_date']))],
            ['Salesperson', (string) ($order['executive_name'] ?? '-')],
            ['Status', OrderStatus::label((string) $order['status'])],
            ['Total weight', self::qty((string) $order['total_weight_kg']) . ' KG'],
        ];

        // SKU narrower than A4 had it: most catalogue rows have sku ===
        // product_name (see skuLabel()), so the column is blank for them —
        // Description earns the width instead. Full product name, no
        // mb_substr cut-off; long/Marathi names wrap within the column.
        $columns = [['#', 8, 'C'], ['Description', 60], ['SKU', 14], ['Qty', 16, 'R'], ['Rate', 16, 'R'], ['Amount', 16, 'R']];
        $tableRows = $pdf->tableHeadHtml($columns);

        foreach ($items as $index => $item) {
            $tableRows .= $pdf->tableRowHtml($columns, [
                (string) ($index + 1),
                (string) $item['product_name'],
                self::skuLabel($item),
                self::qty((string) $item['quantity']),
                $pdf->money((string) $item['unit_price']),
                $pdf->money((string) $item['line_total']),
            ], $index);
        }

        $tableHtml = '<table width="100%" style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</tbody></table>';

        $html = '<div style="font-family:devanagari;font-size:10.5px;">';
        $html .= '<div>';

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
        self::bootMpdf();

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
            ['Salesperson', (string) ($order['executive_name'] ?? '-')],
            ['Total quantity', self::qty((string) $order['total_quantity'])],
            ['Total weight', self::qty((string) $order['total_weight_kg']) . ' KG'],
        ];

        $columns = [['#', 8, 'C'], ['Description', 64], ['SKU', 14], ['Qty', 22, 'R'], ['Weight (KG)', 22, 'R']];
        $tableRows = $pdf->tableHeadHtml($columns);

        foreach ($items as $index => $item) {
            $tableRows .= $pdf->tableRowHtml($columns, [
                (string) ($index + 1),
                (string) $item['product_name'],
                self::skuLabel($item),
                self::qty((string) $item['quantity']),
                self::qty((string) $item['weight_kg']),
            ], $index);
        }

        // Totals row — a plain top border, not the old filled grey band.
        $tableRows .= sprintf(
            '<tr style="border-top:0.4mm solid rgb(%s);"><td colspan="2" style="text-align:right;padding:4px 2px;font-family:helvetica;font-size:9.5px;font-weight:bold;color:rgb(%s);">TOTAL</td>
             <td align="right" style="padding:4px 2px;"><span style="font-family:devanagari;font-size:9.5px;font-weight:bold;color:rgb(%s);">%s</span></td>
             <td align="right" style="padding:4px 2px;"><span style="font-family:devanagari;font-size:9.5px;font-weight:bold;color:rgb(%s);">%s</span></td></tr>',
            implode(',', self::BRAND),
            implode(',', self::INK),
            implode(',', self::INK),
            self::esc(self::qty((string) $order['total_quantity'])),
            implode(',', self::INK),
            self::esc(self::qty((string) $order['total_weight_kg']))
        );

        $tableHtml = '<table width="100%" style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</tbody></table>';

        $html = '<div style="font-family:devanagari;font-size:10.5px;">';
        $html .= '<div>';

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
                    <div style="font-family:devanagari;font-size:9.5px;font-weight:bold;color:rgb(%s);">%s</div>
                    <div style="font-family:helvetica;font-size:8.5px;color:rgb(%s);margin-top:12px;">%s</div>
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

    // =================================================================
    // Credit note — Vehicle Planning Phase 7G3A
    // =================================================================
    /**
     * Unlike taxInvoice()/purchaseOrder()/deliveryChallan(), a credit note
     * carries its own is_inter_state/place_of_supply and every monetary
     * component directly on credit_notes itself (the whole point of an
     * append-only, immutable financial document) — there is no separate
     * authoritative $order/$invoice to defer to the way taxInvoice() defers
     * to $invoice over $order. So $creditNote here is expected to already
     * carry order_number/invoice_number/created_by_name as flat
     * presentation fields (resolved by DocumentController's own loader
     * query), and every monetary/tax/quantity figure below is read
     * verbatim from the stored row — never recomputed, matching 7G2's own
     * cumulative Model-C monetary allocation and the always-zero round-off
     * invariants, which this method must never re-derive or second-guess.
     */
    public static function creditNote(array $creditNote, array $items, array $tenant, array $retailer, ?array $address, ?string $legacyNote = null): string
    {
        self::bootMpdf();

        $pdf = new self();
        $pdf->configure('Credit Note', $tenant, true, (string) $creditNote['credit_note_number'], $legacyNote);

        $interState = (int) $creditNote['is_inter_state'] === 1;

        // ---- The two parties -------------------------------------------
        $retailerPanel = array_values(array_filter([
            ['', (string) ($retailer['shop_name'] ?? '')],
            ['', (string) ($address['address_line1'] ?? '')],
            ['', trim(((string) ($address['city'] ?? '')) . ' ' . ((string) ($address['pincode'] ?? '')))],
            ['GSTIN', ($retailer['gstin'] ?? '') !== '' ? (string) $retailer['gstin'] : 'Unregistered'],
        ], static fn (array $r): bool => trim($r[1]) !== ''));

        $noteDetails = array_values(array_filter([
            ['Credit note no', (string) $creditNote['credit_note_number']],
            ['Date', date('d M Y', strtotime((string) ($creditNote['finalized_at'] ?? $creditNote['created_at'])))],
            ['Status', (string) $creditNote['status']],
            ['Order no', (string) ($creditNote['order_number'] ?? '-')],
            ['Invoice no', (string) ($creditNote['invoice_number'] ?? '-')],
            ['Place of supply', (string) ($creditNote['place_of_supply'] ?? '-')],
            ['Issued by', (string) ($creditNote['created_by_name'] ?? '-')],
        ], static fn (array $r): bool => trim((string) $r[1]) !== ''));

        // ---- Lines -------------------------------------------------------
        // Wider column set than taxInvoice()'s (Discount and SKU are their
        // own columns here, per the approved 7G3 field set) — a different
        // document with a different required column list, still built from
        // the same tableHeadHtml()/tableRowHtml() shared helpers and the
        // same visual language.
        $columns = $interState
            ? [['#', 6, 'C'], ['Description', 34], ['SKU', 12], ['Qty', 10, 'R'], ['Unit', 8, 'C'], ['Rate', 12, 'R'],
               ['Discount', 12, 'R'], ['Taxable', 13, 'R'], ['IGST', 11, 'R'], ['Amount', 12, 'R']]
            : [['#', 6, 'C'], ['Description', 34], ['SKU', 12], ['Qty', 10, 'R'], ['Unit', 8, 'C'], ['Rate', 12, 'R'],
               ['Discount', 12, 'R'], ['Taxable', 13, 'R'], ['GST', 11, 'R'], ['Amount', 12, 'R']];

        $tableRows = $pdf->tableHeadHtml($columns, 7.5);

        foreach ($items as $index => $item) {
            $taxAmount = $interState
                ? (string) $item['igst_amount']
                : Money::add((string) $item['cgst_amount'], (string) $item['sgst_amount']);

            $values = [
                (string) ($index + 1),
                (string) $item['product_name'],
                self::skuLabel($item),
                self::qty((string) $item['quantity']),
                (string) ($item['unit_code'] ?? '-'),
                $pdf->money((string) $item['rate']),
                $pdf->money((string) $item['discount_amount']),
                $pdf->money((string) $item['taxable_amount']),
                $pdf->money($taxAmount),
                $pdf->money((string) $item['line_total']),
            ];
            $tableRows .= $pdf->tableRowHtml($columns, $values, $index, 8.5);
        }

        $tableHtml = '<table width="100%" style="border-collapse:collapse;margin-top:6px;">' . $tableRows . '</tbody></table>';

        // ---- Totals --------------------------------------------------
        // Every figure below is read verbatim from the stored credit_notes
        // row, never recomputed — the same rule taxInvoice() follows by
        // reading $invoice (the frozen snapshot) rather than $order (the
        // live row), for the identical reason: a document, once issued,
        // must display exactly what was issued on every future reprint.
        $totalRows = [
            ['Subtotal', 'Rs. ' . $pdf->money((string) $creditNote['subtotal'])],
            ['Discount', 'Rs. ' . $pdf->money((string) $creditNote['discount_amount'])],
            ['Taxable value', 'Rs. ' . $pdf->money((string) $creditNote['taxable_amount'])],
        ];

        if ($interState) {
            $totalRows[] = ['IGST', 'Rs. ' . $pdf->money((string) $creditNote['igst_amount'])];
        } else {
            $totalRows[] = ['CGST', 'Rs. ' . $pdf->money((string) $creditNote['cgst_amount'])];
            $totalRows[] = ['SGST', 'Rs. ' . $pdf->money((string) $creditNote['sgst_amount'])];
        }

        if (Money::compare((string) $creditNote['cess_amount'], '0') > 0) {
            $totalRows[] = ['Cess', 'Rs. ' . $pdf->money((string) $creditNote['cess_amount'])];
        }

        // Round off is always shown, even at 0.00 — unlike taxInvoice()
        // (which omits the row when zero), a credit note's round_off is
        // ALWAYS 0.00 under Phase 7G2's ROUND_OFF_POLICY, and showing it
        // explicitly documents that policy on the document itself rather
        // than silently omitting the row.
        $totalRows[] = ['Round off', 'Rs. ' . $pdf->money((string) $creditNote['round_off'])];

        // ---- Assemble full document --------------------------------------
        $html = '<div style="font-family:devanagari;font-size:10.5px;">';
        $html .= '<div>';

        $half = (self::CONTENT_W - 6) / 2;
        $html .= '<table width="100%" style="border-collapse:collapse;">
                    <tr>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Retailer', $retailerPanel);
        $html .= '</td>
                        <td width="6"></td>
                        <td width="' . $half . '">';
        $html .= $pdf->panelHtml('Credit note details', $noteDetails);
        $html .= '</td>
                    </tr>
                </table>';

        $html .= $tableHtml;
        $html .= $pdf->totalsHtml($totalRows, 'Credit note total', $pdf->money((string) $creditNote['total_amount']));
        // reason is arbitrary Admin-entered free text — noteHtml() already
        // routes its $body argument through self::esc() internally (see
        // noteHtml() above), so this is the same escaping every other
        // free-text field on every other document already goes through.
        // No raw interpolation.
        $html .= $pdf->noteHtml('Reason', (string) $creditNote['reason']);

        $html .= $pdf->signatureHtml((string) ($tenant['name'] ?? ''));
        $html .= '</div>';
        $html .= $pdf->footerHtml();
        $html .= '</div>';

        return $pdf->render($html);
    }
}
