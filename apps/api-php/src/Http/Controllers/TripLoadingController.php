<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\TripLoadingService;

/**
 * P28d — GET /vehicle-plans/{id}/loading-checks (loading state, current planned lines, check history, gate and bypass
 * status) and POST /vehicle-plans/{id}/loading-checks (record one physical count). SUPER_ADMIN only (route table + this
 * explicit second gate). A loading check never posts stock or raises an invoice: dispatch stays the only owner of both.
 */
final class TripLoadingController
{
    public function show(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(TripLoadingService::state($params['id']));
    }

    public function record(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $input = $request->all();
        $data = Validator::validate($input, [
            'idempotencyKey' => 'required|uuid',
            'basedOnContentVersion' => 'required|int|min:0',
            'note' => 'nullable|string|max:500',
        ]);
        $lines = $input['lines'] ?? null;
        if (!is_array($lines) || $lines === [] || !array_is_list($lines)) {
            throw HttpException::validation(['lines' => ['Count every planned line.']], 'Count every planned line.');
        }
        foreach ($lines as $i => $l) {
            if (!is_array($l) || !\App\Support\Uuid::isValid((string) ($l['vehiclePlanOrderItemId'] ?? ''))) {
                throw HttpException::validation(["lines.$i" => ['Each line needs its planned-line identifier.']], 'Each line needs its planned-line identifier.');
            }
        }
        $data['lines'] = $lines;

        Response::json(TripLoadingService::recordCheck($params['id'], $data));
    }
}
