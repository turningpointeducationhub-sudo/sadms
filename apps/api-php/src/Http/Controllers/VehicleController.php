<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Vehicle Master — Vehicle Planning Phase 1.
 *
 * Not one of the generic Masters/Crud resources (see MastersController):
 * this needs two independently-unique fields (code AND registrationNumber,
 * not just one), and a normalize-then-validate-then-check-uniqueness order
 * Crud's generic store()/update() does not do. Closest existing shape is
 * ProductController, minus the pricing/stock/bag machinery this has no
 * equivalent of.
 *
 * V1 access is SUPER_ADMIN only for every verb, including read — unlike the
 * Masters convention (read open to SUPER_ADMIN + SALES_EXECUTIVE). A Sales
 * Executive has no reason to browse Vehicle Master in V1: only SUPER_ADMIN
 * can ever drive an order to DISPATCHED (OrderStatus::PERMITTED_BY_ROLE), and
 * the future Vehicle Plan screens this master feeds are SUPER_ADMIN-only for
 * the same reason. Recommendation for later: if a Vehicle Plan screen is ever
 * opened to Sales Executives, broaden GET /vehicles/options first (read-only,
 * lowest blast radius) rather than the full resource.
 */
final class VehicleController
{
    private const SORTABLE = ['code', 'registration_number', 'vehicle_type', 'created_at'];

    private const RULES = [
        'code' => 'required|string|max:30',
        'registrationNumber' => 'required|string|max:20',
        'vehicleType' => 'nullable|string|max:40',
        'maxWeightKg' => 'nullable|number|min:0',
        'maxVolumeLtr' => 'nullable|number|min:0',
        'defaultDriverName' => 'nullable|string|max:160',
        'defaultDriverPhone' => 'nullable|string|digits:10',
        'notes' => 'nullable|string|max:1000',
        'isActive' => 'nullable|bool',
    ];

    /** Fields trimmed before validation's length checks and before hitting the database — a code or phone padded with pasted whitespace should not silently fail a uniqueness check that only ever compares the trimmed form. */
    private const TRIMMED = ['code', 'registrationNumber', 'defaultDriverName', 'defaultDriverPhone', 'notes'];

    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'code');

        $where = ['tenant_id = :tenant', 'deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $where[] = '(code LIKE :s0 OR registration_number LIKE :s1 OR default_driver_name LIKE :s2)';
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }

        if ($request->query('isActive') !== null) {
            $where[] = 'is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM vehicles WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT * FROM vehicles WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql,
                $query->orderBy(),
                $query->perPage,
                $query->offset()
            ),
            $params
        );

        Response::paginated(Presenter::rows($rows), $total, $query->page, $query->perPage);
    }

    /**
     * Lightweight list for the future Vehicle Plan picker — richer than the
     * generic Crud::options() shape (id/label/sublabel only), because that
     * screen needs capacity and driver defaults up front rather than a
     * second round trip per vehicle selected.
     */
    public function options(Request $request): never
    {
        $rows = Database::select(
            'SELECT id, code, registration_number, vehicle_type, max_weight_kg, max_volume_ltr,
                    default_driver_name, default_driver_phone
               FROM vehicles
              WHERE tenant_id = :tenant AND deleted_at IS NULL AND is_active = 1
              ORDER BY code ASC LIMIT 500',
            ['tenant' => Auth::tenantId()]
        );

        Response::json(Presenter::rows($rows));
    }

    public function show(Request $request, array $params): never
    {
        Response::json(Presenter::row($this->find($params['id'])));
    }

    public function store(Request $request): never
    {
        $data = $this->normalize(Validator::validate($request->all(), self::RULES));
        $this->assertRequiredAfterTrim($data);
        $this->assertUnique('code', 'code', $data['code'], null);
        $this->assertUnique('registration_number', 'registrationNumber', $data['registrationNumber'], null);

        $id = Uuid::v4();
        Database::insert('vehicles', ['id' => $id, 'tenant_id' => Auth::tenantId()] + $this->columns($data));

        Audit::record('created', 'vehicle', $id, 'Vehicle ' . $data['code'] . ' created');

        Response::created(Presenter::row($this->find($id)));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        $rules = array_intersect_key(self::RULES, $request->all());
        $data = $this->normalize(Validator::validate($request->all(), $rules));
        $this->assertRequiredAfterTrim($data, $existing);

        if (isset($data['code'])) {
            $this->assertUnique('code', 'code', $data['code'], $existing['id']);
        }
        if (isset($data['registrationNumber'])) {
            $this->assertUnique('registration_number', 'registrationNumber', $data['registrationNumber'], $existing['id']);
        }

        if ($data !== []) {
            Database::update('vehicles', $this->columns($data), 'id = :id AND tenant_id = :tenant',
                ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
        }

        Audit::record('updated', 'vehicle', $existing['id'], 'Vehicle ' . $existing['code'] . ' updated');

        Response::json(Presenter::row($this->find($existing['id'])));
    }

    public function destroy(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        /*
         * Soft delete only — a vehicle_plans row (Vehicle Planning Phase 2+)
         * carries its own snapshot of registration/type/capacity and can
         * therefore always be rendered correctly even after the vehicle it
         * points at is deleted; the vehicle_id FK itself has no ON DELETE
         * clause, so a hard delete here would simply be refused by the
         * database once a plan exists. Both unique fields are released the
         * same way Crud::destroy()/ProductController::destroy() release
         * theirs, so the code/registration number can be reused.
         */
        Database::update('vehicles', [
            'deleted_at' => Clock::utc(),
            'is_active' => 0,
            'code' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['code'],
            'registration_number' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['registration_number'],
        ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

        Audit::record('deleted', 'vehicle', $existing['id'], 'Vehicle ' . $existing['code'] . ' deleted');

        Response::noContent();
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT * FROM vehicles WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Vehicle');
        }

        return $row;
    }

    private function normalize(array $data): array
    {
        foreach (self::TRIMMED as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }

        return $data;
    }

    /**
     * Validator's `required` check runs before trimming, so a value of a
     * single space passes it and would otherwise reach the database as an
     * empty code/registration number once trimmed.
     */
    private function assertRequiredAfterTrim(array $data, ?array $existing = null): void
    {
        $code = $data['code'] ?? $existing['code'] ?? null;
        if ($code === '') {
            throw HttpException::validation(['code' => ['Code is required.']]);
        }

        $registration = $data['registrationNumber'] ?? $existing['registration_number'] ?? null;
        if ($registration === '') {
            throw HttpException::validation(['registrationNumber' => ['Registration number is required.']]);
        }
    }

    /**
     * Pre-checked explicitly rather than left to the database's unique index
     * plus a caught PDOException: this project's 1062-to-409 translation
     * (public_html/index.php) lives outside this app's own src/ tree — it is
     * the production front controller's job, not a class this codebase ships
     * — so a controller cannot rely on it existing in every environment this
     * runs in. The unique index stays as the actual safety net for a race
     * between two simultaneous requests; this check is what turns the common
     * case into a clean, field-targeted 409 instead of a raw SQL error.
     */
    private function assertUnique(string $column, string $field, string $value, ?string $excludeId): void
    {
        $sql = "SELECT 1 FROM vehicles WHERE tenant_id = :tenant AND `$column` = :value AND deleted_at IS NULL";
        $params = ['tenant' => Auth::tenantId(), 'value' => $value];

        if ($excludeId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeId;
        }

        if (Database::scalar($sql, $params) !== null) {
            $label = $field === 'registrationNumber' ? 'registration number' : 'code';
            $message = 'That vehicle ' . $label . ' is already in use.';
            throw new HttpException('CONFLICT', $message, 409, [$field => [$message]]);
        }
    }

    private function columns(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $column = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key) ?? $key);
            $out[$column] = is_bool($value) ? (int) $value : $value;
        }

        return $out;
    }
}
