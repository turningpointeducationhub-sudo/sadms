<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\CaSalesExportService;
use App\Support\Uuid;

/**
 * CA / Tally sales export (local build, 2026-10-04). SUPER_ADMIN only — enforced on the route AND re-checked
 * here, because this file hands out every invoice of the company. Tenant always comes from the session.
 * See CaSalesExportService for what is exported and CaSalesExportProfile for the column decisions.
 */
final class CaSalesExportController
{
    public function profile(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(CaSalesExportService::profile());
    }

    public function preview(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        [$from, $to, $retailerId] = self::filters($request->queryAll());
        Response::json(CaSalesExportService::preview($from, $to, $retailerId));
    }

    public function generate(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        [$from, $to, $retailerId] = self::filters($request->all());
        Response::created(CaSalesExportService::generate(
            $from, $to, $retailerId,
            $request->input('excludeBlocked') === true,
            $request->input('acknowledgeOverlap') === true,
            $request->input('acknowledgeTallyAgent') === true,
        ));
    }

    public function history(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        Response::json(CaSalesExportService::history());
    }

    /** The exact stored bytes of the original batch — never regenerated. */
    public function download(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $file = CaSalesExportService::file(self::batchId($params));

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $file['fileName'] . '"');
        header('Content-Length: ' . strlen($file['content']));
        header('X-Content-SHA256: ' . $file['sha256']);
        header('Cache-Control: no-store');
        echo $file['content'];
        exit;
    }

    public function confirmImported(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $note = $request->input('note');
        Response::json(CaSalesExportService::confirmImported(self::batchId($params), is_string($note) ? $note : null));
    }

    /** @return array{0:string,1:string,2:?string} */
    private static function filters(array $input): array
    {
        $from = $input['from'] ?? null;
        $to = $input['to'] ?? null;
        $errors = [];
        if (!is_string($from) || $from === '') {
            $errors['from'] = ['Choose a start date.'];
        }
        if (!is_string($to) || $to === '') {
            $errors['to'] = ['Choose an end date.'];
        }
        $retailerId = $input['retailerId'] ?? null;
        if ($retailerId === '' ) {
            $retailerId = null;
        }
        if ($retailerId !== null && (!is_string($retailerId) || !Uuid::isValid($retailerId))) {
            $errors['retailerId'] = ['Choose a retailer from the list.'];
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return [$from, $to, $retailerId];
    }

    private static function batchId(array $params): string
    {
        $id = (string) ($params['id'] ?? '');
        if (!Uuid::isValid($id)) {
            throw HttpException::notFound('Export batch');
        }

        return $id;
    }
}
