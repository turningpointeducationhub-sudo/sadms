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
 * Godown / Dispatch Location Master — Vehicle Planning Phase 5E.
 *
 * A logistics starting-location master only. Deliberately does NOT
 * introduce multi-warehouse inventory: no stock/product/quantity field
 * anywhere here, and products.stock_qty remains the single flat pool it
 * already was before this phase (confirmed by direct schema inspection —
 * see this phase's own audit, not assumed).
 *
 * SUPER_ADMIN only, every verb — mirrors DriverController's/
 * VehicleController's own model exactly, including this class's structure
 * (RULES/UPDATE_RULES, find(), assertRequiredAfterTrim(), assertUniqueCode(),
 * present()).
 */
final class GodownController
{
    private const SORTABLE = ['code', 'name', 'created_at'];

    private const RULES = [
        'code' => 'required|string|max:50',
        'name' => 'required|string|max:160',
        'address' => 'nullable|string|max:400',
        'latitude' => 'nullable|number',
        'longitude' => 'nullable|number',
        'isDefault' => 'nullable|bool',
        'isActive' => 'nullable|bool',
        'notes' => 'nullable|string|max:1000',
    ];

    private const TRIMMED = ['code', 'name', 'address', 'notes'];

    public function index(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $query = new ListQuery($request, self::SORTABLE, 'code');

        $where = ['tenant_id = :tenant', 'deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $where[] = '(code LIKE :s0 OR name LIKE :s1 OR address LIKE :s2)';
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }

        if ($request->query('isActive') !== null) {
            $where[] = 'is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM godowns WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf('SELECT * FROM godowns WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy(''), $query->perPage, $query->offset()),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    /** Lightweight list for the Vehicle Plan Create/Edit godown picker — active, non-deleted only. */
    public function options(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $rows = Database::select(
            'SELECT id, code, name, address, latitude, longitude, is_default
               FROM godowns
              WHERE tenant_id = :tenant AND deleted_at IS NULL AND is_active = 1
              ORDER BY name ASC LIMIT 500',
            ['tenant' => Auth::tenantId()]
        );

        Response::json(Presenter::rows($rows));
    }

    public function show(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json($this->present($this->find($params['id'])));
    }

    public function store(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $data = $this->normalize(Validator::validate($request->all(), self::RULES));
        $this->assertRequiredAfterTrim($data);
        $this->assertUniqueCode($data['code'], null);
        $this->assertValidCoordinatePair($data);

        $godownId = Uuid::v4();
        $tenantId = Auth::tenantId();
        $makeDefault = !empty($data['isDefault']);

        Database::transaction(function () use ($data, $godownId, $tenantId, $makeDefault): void {
            // A deterministic tenant-level lock — see this method's own
            // reasoning in the migration/controller doc comments: MariaDB
            // forbids a generated-column uniqueness guard on this table
            // (it has an ON DELETE CASCADE FK, the same Phase 1 restriction
            // already discovered for vehicle_plan_orders.active_order_id),
            // so "at most one default" is enforced here instead, by
            // locking the tenant row before touching any godown's
            // is_default flag — two concurrent "make this the default"
            // requests for the same tenant serialise on this lock rather
            // than racing each other. Cheap and safe: this is a rare admin
            // action, never a hot path.
            if ($makeDefault) {
                $this->lockTenant($tenantId);
                Database::run('UPDATE godowns SET is_default = 0 WHERE tenant_id = :t AND is_default = 1', ['t' => $tenantId]);
            }

            Database::insert('godowns', [
                'id' => $godownId,
                'tenant_id' => $tenantId,
                'code' => $data['code'],
                'name' => $data['name'],
                'address' => $data['address'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'is_default' => $makeDefault ? 1 : 0,
                'is_active' => array_key_exists('isActive', $data) ? (int) $data['isActive'] : 1,
                'notes' => $data['notes'] ?? null,
            ]);
        });

        Audit::record('created', 'godown', $godownId, 'Godown ' . $data['name'] . ' created');

        Response::created($this->present($this->find($godownId)));
    }

    public function update(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $existing = $this->find($params['id']);

        $rules = array_intersect_key(self::RULES, $request->all());
        $data = $this->normalize(Validator::validate($request->all(), $rules));
        $this->assertRequiredAfterTrim($data, $existing);

        if (isset($data['code'])) {
            $this->assertUniqueCode($data['code'], $existing['id']);
        }
        $this->assertValidCoordinatePair(array_merge(
            ['latitude' => $existing['latitude'], 'longitude' => $existing['longitude']],
            $data
        ));

        $tenantId = Auth::tenantId();
        $makeDefault = array_key_exists('isDefault', $data) && !empty($data['isDefault']);
        // Deactivating a currently-default godown must clear its own
        // default flag too — an inactive row is never "the" default,
        // matching the audit's explicit "deactivating/deleting the
        // default must clear its default flag" rule. It does NOT promote
        // another godown; the tenant is simply left with no default until
        // an admin explicitly picks one.
        $deactivatingDefault = array_key_exists('isActive', $data) && !$data['isActive'] && (int) $existing['is_default'] === 1;

        Database::transaction(function () use ($existing, $data, $tenantId, $makeDefault, $deactivatingDefault): void {
            if ($makeDefault) {
                $this->lockTenant($tenantId);
                Database::run('UPDATE godowns SET is_default = 0 WHERE tenant_id = :t AND id != :id AND is_default = 1',
                    ['t' => $tenantId, 'id' => $existing['id']]);
            }

            $fields = [];
            foreach ([
                'code' => 'code', 'name' => 'name', 'address' => 'address',
                'latitude' => 'latitude', 'longitude' => 'longitude',
                'notes' => 'notes', 'isActive' => 'is_active',
            ] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $fields[$column] = is_bool($data[$key]) ? (int) $data[$key] : $data[$key];
                }
            }
            if ($makeDefault) {
                $fields['is_default'] = 1;
            } elseif ($deactivatingDefault) {
                $fields['is_default'] = 0;
            }

            if ($fields !== []) {
                Database::update('godowns', $fields, 'id = :id AND tenant_id = :tenant',
                    ['id' => $existing['id'], 'tenant' => $tenantId]);
            }
        });

        Audit::record('updated', 'godown', $existing['id'], 'Godown ' . $existing['name'] . ' updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    public function destroy(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $existing = $this->find($params['id']);

        // Soft delete only — a vehicle_plans row may reference this godown
        // via godown_id (ON DELETE SET NULL is the structural safety net,
        // not the primary mechanism), and every plan's own
        // dispatch_location_name/address/latitude/longitude snapshot must
        // remain exactly as it was regardless of what happens to this
        // row. Code is released via the same del:{id8}:{original} mangle
        // Vehicle/Driver Master already use.
        Database::update('godowns', [
            'deleted_at' => Clock::utc(),
            'is_active' => 0,
            'is_default' => 0,
            'code' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['code'],
        ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

        Audit::record('deleted', 'godown', $existing['id'], 'Godown ' . $existing['name'] . ' removed');

        Response::noContent();
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT * FROM godowns WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Godown');
        }

        return $row;
    }

    /** A deterministic tenant-level lock for default-switching — see store()'s own doc comment for why. */
    private function lockTenant(string $tenantId): void
    {
        Database::selectOne('SELECT id FROM tenants WHERE id = :id FOR UPDATE', ['id' => $tenantId]);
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

    private function assertRequiredAfterTrim(array $data, ?array $existing = null): void
    {
        $code = $data['code'] ?? $existing['code'] ?? null;
        if ($code === '') {
            throw HttpException::validation(['code' => ['Code is required.']]);
        }

        $name = $data['name'] ?? $existing['name'] ?? null;
        if ($name === '') {
            throw HttpException::validation(['name' => ['Name is required.']]);
        }
    }

    private function assertUniqueCode(string $code, ?string $excludeId): void
    {
        $sql = 'SELECT 1 FROM godowns WHERE tenant_id = :tenant AND code = :code AND deleted_at IS NULL';
        $params = ['tenant' => Auth::tenantId(), 'code' => $code];

        if ($excludeId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeId;
        }

        if (Database::scalar($sql, $params) !== null) {
            $message = 'That godown code is already in use.';
            throw new HttpException('CONFLICT', $message, 409, ['code' => [$message]]);
        }
    }

    /**
     * Both present or both absent; range-checked; (0,0) rejected as
     * "unavailable" for this logistics context — the exact
     * VehiclePlanService::validCoordinates() rule from Phase 5B, applied
     * here as a hard validation error (not a silent normalize-to-null)
     * since this is direct master-data entry, not a derived snapshot.
     * GPS itself stays optional throughout: both blank is always fine.
     */
    private function assertValidCoordinatePair(array $data): void
    {
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;

        if ($lat === null && $lng === null) {
            return;
        }

        if ($lat === null || $lng === null) {
            throw HttpException::validation([
                'latitude' => ['Latitude and longitude must both be provided together, or both left blank.'],
            ]);
        }

        $latF = (float) $lat;
        $lngF = (float) $lng;

        if ($latF < -90 || $latF > 90) {
            throw HttpException::validation(['latitude' => ['Latitude must be between -90 and 90.']]);
        }
        if ($lngF < -180 || $lngF > 180) {
            throw HttpException::validation(['longitude' => ['Longitude must be between -180 and 180.']]);
        }
        if ($latF === 0.0 && $lngF === 0.0) {
            throw HttpException::validation([
                'latitude' => ['(0, 0) is not a valid location. Enter the actual coordinates, or leave both blank.'],
            ]);
        }
    }

    private function present(array $row): array
    {
        return [
            'id' => $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'address' => $row['address'] ?? null,
            'latitude' => $row['latitude'] !== null ? (float) $row['latitude'] : null,
            'longitude' => $row['longitude'] !== null ? (float) $row['longitude'] : null,
            'isDefault' => (bool) $row['is_default'],
            'isActive' => (bool) $row['is_active'],
            'notes' => $row['notes'] ?? null,
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }
}
