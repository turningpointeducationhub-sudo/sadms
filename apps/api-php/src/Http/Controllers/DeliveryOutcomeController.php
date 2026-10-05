<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DeliveryCollectionService;

/**
 * P21 — what happened at the door, for the office.
 *
 * GET  /orders/{id}/delivery-outcomes                          SUPER_ADMIN, SALES_EXECUTIVE (own shops only)
 * POST /orders/{id}/delivery-collections/{collectionId}/clear  SUPER_ADMIN — a driver-collected cheque cleared
 * POST /orders/{id}/delivery-collections/{collectionId}/bounce SUPER_ADMIN — it bounced (never counted as paid)
 *
 * The order lookup applies Auth::orderScope() — the same rule GET /orders/{id} and the payments card use — so a Sales
 * Executive only reaches orders of their own shops and nobody reaches another tenant's order (both are a plain 404).
 */
final class DeliveryOutcomeController
{
    public function outcomes(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN', 'SALES_EXECUTIVE');

        Response::json(DeliveryCollectionService::outcomesForOrder($this->findOrder($params['id'])));
    }

    public function clearCheque(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $this->findOrder($params['id']);

        $data = Validator::validate($request->all(), [
            'clearedOn' => 'required|date',
            'note' => 'nullable|string|max:500',
        ]);

        Response::json(DeliveryCollectionService::clearCheque(
            $params['id'], $params['collectionId'], (string) $data['clearedOn'], isset($data['note']) ? trim((string) $data['note']) ?: null : null
        ));
    }

    public function bounceCheque(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $this->findOrder($params['id']);

        $data = Validator::validate($request->all(), [
            'reason' => 'required|string|min:3|max:500',
        ]);

        Response::json(DeliveryCollectionService::bounceCheque($params['id'], $params['collectionId'], trim((string) $data['reason'])));
    }

    /** @return array<string,mixed> */
    private function findOrder(string $orderId): array
    {
        [$scopeSql, $scopeParams] = Auth::orderScope('o');

        $order = Database::selectOne(
            'SELECT o.* FROM orders o WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scopeSql,
            ['id' => $orderId, 't' => Auth::tenantId()] + $scopeParams
        );

        return $order ?? throw HttpException::notFound('Order');
    }
}
