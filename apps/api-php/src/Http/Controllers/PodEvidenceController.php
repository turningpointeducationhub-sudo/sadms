<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\PodEvidenceService;

/**
 * Proof of Delivery evidence — Vehicle Planning Phase 6E1. Thin HTTP shell,
 * same shape as DriverPortalController: validate the request envelope,
 * then hand off to PodEvidenceService, which owns every authorization/
 * ownership/lifecycle decision. Never touches OrderService, never calls
 * any DriverPortalService delivery-write method.
 */
final class PodEvidenceController
{
    /** Matches PodImageProcessor::MAX_RAW_BYTES — kept in sync deliberately, not shared, per this class's own doc comment on why. */
    private const MAX_RAW_BYTES = 5 * 1024 * 1024;

    public function stage(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        // $_POST first, request->all() as fallback — a multipart/form-data
        // body leaves php://input empty (PHP already consumed it to
        // populate $_POST/$_FILES), and Request::all() falls back to
        // $_POST only when raw-body JSON-decoding itself fails, not when
        // the raw body is simply empty. Same established workaround
        // AttendanceController::punchIn()/punchOut() already use for this
        // identical multipart-plus-file shape.
        $data = Validator::validate($_POST ?: $request->all(), [
            'evidenceType' => 'required|in:DELIVERY_PHOTO,SIGNATURE,EXCEPTION_PHOTO',
            'uploadToken' => 'required|uuid',
            'deliveryEventId' => 'required|uuid',
        ]);

        $rawBytes = $this->readUploadedFile();

        Response::json(PodEvidenceService::stage(
            $params['id'],
            $params['orderId'],
            (string) $data['deliveryEventId'],
            (string) $data['evidenceType'],
            (string) $data['uploadToken'],
            $rawBytes,
        ), 201);
    }

    public function finalize(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        Response::json(PodEvidenceService::finalize($params['evidenceId']));
    }

    public function resolveDeliveredEvent(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        Response::json(['deliveryEventId' => PodEvidenceService::resolveDeliveredEventId($params['id'], $params['orderId'])]);
    }

    /**
     * GET /vehicle-plans/{id}/orders/{orderId}/pod-evidence — Vehicle
     * Planning Phase 6E3. Admin-only read; SUPER_ADMIN is enforced both
     * here (route-array-mirroring second gate, same shape every other
     * method in this class and VehiclePlanController already use) and
     * again inside PodEvidenceService::adminEvidenceForOrder() itself.
     */
    public function adminEvidence(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(PodEvidenceService::adminEvidenceForOrder($params['id'], $params['orderId']));
    }

    /**
     * GET /orders/{orderId}/pod-evidence — Vehicle Planning Phase 6E3B.
     * Admin-only read, reachable from the Orders list / Order Detail
     * without knowing which plan (if any is still active) the order
     * belongs to — see PodEvidenceService::adminEvidenceForOrderOnly()'s
     * own doc comment for why no planId is needed.
     */
    public function adminEvidenceForOrder(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(PodEvidenceService::adminEvidenceForOrderOnly($params['orderId']));
    }

    public function view(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN', 'DRIVER');

        $evidence = PodEvidenceService::authorizeAndLoadForView($params['evidenceId']);

        header('Content-Type: ' . $evidence['mimeType']);
        // Always inline — V1 has no "download original" affordance, which
        // keeps this to an in-app viewer only, never a link a viewer could
        // save/forward as a standalone file from the browser's UI.
        header('Content-Disposition: inline; filename="evidence"');
        header('Content-Length: ' . $evidence['byteSize']);
        // This is sensitive personal data (a delivery photo, a signature) —
        // never suitable for a shared/proxy cache, unlike DocumentController's
        // regenerable PDFs which use this same directive for a different
        // reason (freshness, not sensitivity).
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');

        readfile($evidence['absolutePath']);
        exit;
    }

    // -----------------------------------------------------------------

    /**
     * Mirrors UploadController::store()'s own multipart-handling exactly —
     * same checks, same order, same messages — but returns raw bytes to
     * the caller rather than writing anything to disk itself; all storage
     * decisions belong to PodEvidenceService/PodImageProcessor, not here.
     */
    private function readUploadedFile(): string
    {
        $file = $_FILES['file'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw HttpException::businessRule('file', 'Choose a photo to upload.');
        }

        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw HttpException::businessRule('file', 'That upload could not be read.');
        }

        if (($file['size'] ?? 0) === 0) {
            throw HttpException::businessRule('file', 'That file is empty.');
        }

        if ($file['size'] > self::MAX_RAW_BYTES) {
            throw HttpException::businessRule('file', 'That image is larger than 5 MB. Please choose a smaller one.');
        }

        // is_uploaded_file, not file_exists — proves the path came from
        // this request's own multipart body rather than being smuggled in.
        if (!is_uploaded_file($file['tmp_name'])) {
            throw HttpException::businessRule('file', 'That upload could not be verified.');
        }

        return (string) file_get_contents($file['tmp_name']);
    }
}
