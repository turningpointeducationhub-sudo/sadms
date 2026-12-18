<?php declare(strict_types=1);

namespace App\Domain;

use App\Support\CompanyLogo;

/**
 * P47 — the customer-facing Product Price List PDF (A4 portrait).
 *
 * Same engine, fonts and logo handling as the live invoices (DocumentBuilder): the vendored mPDF 8.3.1 at
 * vendor/mpdf_staging, the Hind font with OpenType shaping (Devanagari conjuncts render correctly, and Hind carries
 * the ₹ glyph U+20B9), and CompanyLogo for a re-encoded, path-checked logo. No Composer, no exec(), no new
 * extension — PHP 8.2 on Hostinger shared hosting, like the rest of the documents.
 *
 * Rendered on demand and streamed; never written to disk (mPDF's own tempDir aside), so no earlier list can be
 * served again.
 *
 * Customer-facing by construction: render() receives only product name, unit, retail price and the GST flag —
 * no purchase price, margin, stock, SKU or id ever reaches this class.
 */
final class PriceListDocument
{
    private const BRAND = '16,122,198';   // same accent blue as the invoices
    private const INK = '0,0,0';
    private const MUTED = '51,51,51';
    private const HAIRLINE = '189,189,189';
    private const ZEBRA = '247,247,247';

    /**
     * @param array<string,mixed> $tenant      the live tenants row (name, logo_url)
     * @param array{name:string,phone:string} $salesperson
     * @param list<array{name:string,unit:string,price:?string,taxInclusive:bool}> $rows
     */
    public static function render(array $tenant, array $salesperson, array $rows, \DateTimeImmutable $generatedAtIst): string
    {
        self::bootMpdf();
        $base = dirname(__DIR__, 2) . '/vendor/mpdf_staging';

        $mpdf = new \Mpdf\Mpdf([
            'format' => 'A4',
            'orientation' => 'P',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 18,
            'margin_footer' => 8,
            'fontdata' => [
                'devanagari' => [
                    'R' => 'Hind-Regular.ttf',
                    'B' => 'Hind-Bold.ttf',
                    'useOTL' => 0xFF,
                ],
            ],
            'fontDir' => [$base . '/ttfonts'],
            'default_font' => 'devanagari',
            'tempDir' => $base . '/tmp',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
        $mpdf->SetDisplayMode('default');

        $company = trim((string) ($tenant['name'] ?? ''));
        if ($company === '') {
            $company = trim((string) ($tenant['legal_name'] ?? ''));
        }
        $mpdf->SetTitle('Product Price List — ' . $company);
        $mpdf->SetAuthor($company);
        $mpdf->SetCreator('SADMS');

        $mpdf->SetHTMLFooter(sprintf(
            '<table width="100%%" style="border-top:0.2mm solid rgb(%s);font-size:8.5pt;color:rgb(%s);padding-top:2mm;">
                <tr>
                    <td width="70%%">%s · Product Price List · %s</td>
                    <td width="30%%" style="text-align:right;">Page {PAGENO} of {nbpg}</td>
                </tr>
            </table>',
            self::HAIRLINE, self::MUTED,
            self::esc($company), self::esc($generatedAtIst->format('d M Y'))
        ));

        $mpdf->WriteHTML(self::bodyHtml($tenant, $company, $salesperson, $rows, $generatedAtIst));

        return $mpdf->Output('', 'S');
    }

    private static function bodyHtml(array $tenant, string $company, array $salesperson, array $rows, \DateTimeImmutable $at): string
    {
        $logo = CompanyLogo::dataUri($tenant['logo_url'] ?? null);
        $logoCell = $logo !== null
            ? '<td style="width:45mm;text-align:right;vertical-align:top;"><img src="' . $logo . '" style="height:16mm;"></td>'
            : '<td style="width:1mm;"></td>';

        $gst = PriceListService::gstMode($rows);
        $gstLine = match ($gst) {
            'inclusive' => 'All prices include GST.',
            'exclusive' => 'All prices exclude GST; GST is charged extra as applicable.',
            'mixed' => 'GST treatment differs by product and is shown under each price.',
            default => '',
        };

        $html = '<style>
            body { font-family: devanagari; color: rgb(' . self::INK . '); font-size: 10.5pt; }
            .muted { color: rgb(' . self::MUTED . '); }
            table.list { border-collapse: collapse; width: 100%; }
            table.list thead td { font-weight: bold; font-size: 9.5pt; padding: 2.2mm 1.8mm; border-top: 0.5mm solid rgb(' . self::BRAND . '); border-bottom: 0.5mm solid rgb(' . self::BRAND . '); background: rgb(240,246,252); }
            table.list tbody td { padding: 2mm 1.8mm; border-bottom: 0.15mm solid rgb(' . self::HAIRLINE . '); vertical-align: top; }
            tr.z td { background: rgb(' . self::ZEBRA . '); }
            td.num { text-align: right; white-space: nowrap; }
            .tag { font-size: 7.5pt; color: rgb(' . self::MUTED . '); }
        </style>';

        // ---- Masthead: company left, logo right --------------------------------------------------------------
        $html .= sprintf(
            '<table width="100%%" style="border-collapse:collapse;">
                <tr>
                    <td style="vertical-align:top;">
                        <div style="font-size:17pt;font-weight:bold;">%s</div>
                        <div style="font-size:15pt;font-weight:bold;color:rgb(%s);margin-top:3mm;letter-spacing:0.5pt;">PRODUCT PRICE LIST</div>
                        <div class="muted" style="font-size:9.5pt;margin-top:1mm;">Generated on %s IST</div>
                    </td>
                    %s
                </tr>
            </table>
            <div style="border-top:0.5mm solid rgb(%s);margin:3mm 0 3mm 0;"></div>',
            self::esc($company),
            self::BRAND,
            self::esc($at->format('d M Y, h:i A')),
            $logoCell,
            self::BRAND
        );

        // ---- Salesperson ----------------------------------------------------------------------------------
        $html .= sprintf(
            '<table style="border-collapse:collapse;margin-bottom:4mm;font-size:10.5pt;">
                <tr><td class="muted" style="padding:0.6mm 4mm 0.6mm 0;">Salesperson:</td><td style="font-weight:bold;">%s</td></tr>
                <tr><td class="muted" style="padding:0.6mm 4mm 0.6mm 0;">Contact number:</td><td style="font-weight:bold;">%s</td></tr>
            </table>',
            self::esc($salesperson['name']),
            self::esc($salesperson['phone'])
        );

        if ($gstLine !== '') {
            $html .= '<div class="muted" style="font-size:9pt;margin-bottom:2mm;">' . self::esc($gstLine) . '</div>';
        }

        // ---- The list: <thead> so mPDF repeats the headings on every page; rows never split across pages ----
        $html .= '<table class="list" repeat_header="1" autosize="1" style="overflow:wrap;">
            <thead><tr>
                <td style="width:17mm;text-align:right;white-space:nowrap;">Sr. No.</td>
                <td>Product Name</td>
                <td style="width:38mm;">Unit / Pack Size</td>
                <td style="width:38mm;text-align:right;">Retail Price (₹)</td>
            </tr></thead><tbody>';

        if ($rows === []) {
            $html .= '<tr><td colspan="4" style="text-align:center;padding:6mm;" class="muted">There are no active products in the catalogue.</td></tr>';
        }

        foreach ($rows as $i => $row) {
            $price = self::esc(PriceListService::formatInr($row['price']));
            if ($gst === 'mixed' && $row['price'] !== null) {
                $price .= '<br><span class="tag">' . ($row['taxInclusive'] ? 'incl. GST' : '+ GST') . '</span>';
            }
            $html .= sprintf(
                '<tr%s style="page-break-inside:avoid;"><td class="num">%d</td><td>%s</td><td>%s</td><td class="num">%s</td></tr>',
                $i % 2 === 1 ? ' class="z"' : '',
                $i + 1,
                self::esc($row['name']),
                self::esc($row['unit']),
                $price
            );
        }
        $html .= '</tbody></table>';

        // ---- Notes, once, after the final row -----------------------------------------------------------------
        $html .= '<div style="margin-top:7mm;page-break-inside:avoid;">
            <div style="font-weight:bold;font-size:11pt;color:rgb(' . self::BRAND . ');">Notes</div>
            <div style="margin-top:1.5mm;">• Terms and conditions apply.</div>
            <div style="margin-top:1mm;">• All rates may vary at the time of order.</div>
        </div>';

        return $html;
    }

    private static function esc(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function bootMpdf(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/mpdf_staging/vendor/autoload.php';
        if (!class_exists(\Mpdf\Mpdf::class) && is_readable($autoload)) {
            require_once $autoload;
        }
    }
}
