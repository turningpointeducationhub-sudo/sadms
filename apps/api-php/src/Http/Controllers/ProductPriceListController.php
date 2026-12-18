<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\PriceListDocument;
use App\Domain\PriceListService;
use App\Support\Clock;

/**
 * P47 — "Download Price List (PDF)" on the Products page.
 *
 * Access: SUPER_ADMIN only, the Products management role (product create/edit/delete and stock routes). There is
 * no separate product-export permission in SADMS; Sales Executives and Retailers can browse products but cannot
 * manage them, so they do not get this either. Enforced by the route AND here (defence in depth).
 *
 * Company scope: Auth::tenantId() for the salesperson, the catalogue and the branding — one tenant, never mixed.
 * Read-only apart from one audit row per download (the same "printed" audit the invoices write).
 */
final class ProductPriceListController
{
    /** GET /products/price-list/options — salespersons for the dialog plus what the PDF will contain. */
    public function options(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();

        self::noStoreHeaders();
        Response::json([
            'salespersons' => PriceListService::salespersons($tenantId),
            'catalogue' => PriceListService::summary($tenantId),
        ]);
    }

    /** GET /products/price-list.pdf?salesExecutiveId=<uuid> */
    public function download(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();

        $data = Validator::validate(
            ['salesExecutiveId' => $request->query('salesExecutiveId')],
            ['salesExecutiveId' => 'required|uuid']
        );

        $salesperson = PriceListService::resolveSalesperson($tenantId, (string) $data['salesExecutiveId']);
        $tenant = Database::selectOne('SELECT * FROM tenants WHERE id = :id', ['id' => $tenantId]) ?? [];
        $rows = PriceListService::catalogue($tenantId);
        $now = new \DateTimeImmutable('now', new \DateTimeZone(Clock::BUSINESS_TZ));

        $pdf = PriceListDocument::render($tenant, $salesperson, $rows, $now);
        $filename = PriceListService::filename($salesperson['name'], $now->format('Y-m-d'));

        Audit::record('printed', 'sales_executive', $salesperson['id'],
            sprintf('Downloaded product price list (%d products) for %s', count($rows), $salesperson['name']));

        self::noStoreHeaders();
        header('Content-Type: application/pdf');
        header(sprintf('Content-Disposition: attachment; filename="%s"', $filename));
        header('Content-Length: ' . strlen($pdf));
        // The frontend reads the file name from this header; without it a cross-origin fetch cannot see it.
        header('Access-Control-Expose-Headers: Content-Disposition');

        echo $pdf;
        exit;
    }

    /** Regenerated per request with the latest saved prices: no browser, proxy or CDN may keep a copy. */
    private static function noStoreHeaders(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}
