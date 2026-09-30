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
 * Driver Master — Vehicle Planning Phase 5A.
 *
 * A driver PROFILE (code/name/phone/license/notes) is independent of login
 * access, exactly like retailers.user_id: `drivers.user_id` is nullable, so
 * a driver can exist purely as a Vehicle Plan assignment target with no
 * account at all, or gain one at creation time by supplying email+password
 * — mirroring SalesExecutiveController's "one transaction creates the login
 * and the field profile together" shape, but optionally rather than always,
 * since a driver (unlike a Sales Executive) does not inherently need to
 * sign in for this profile to be useful.
 *
 * Login, once created, reuses the EXISTING auth stack completely
 * unchanged: same /auth/login endpoint, same JWT/session machinery, same
 * must_change_password first-login flow — the only new thing is that
 * AuthController now also resolves a driver_id the same way it already
 * resolves sales_executive_id/retailer_id (see AuthController::login()/
 * refresh()). A driver's phone number IS their login identifier
 * (AuthController::login() already accepts a phone as `identifier` for any
 * role) — no invented login field, no separate authentication path.
 *
 * SUPER_ADMIN only, every verb — mirrors VehicleController's own model and
 * this phase's explicit scope.
 */
final class DriverController
{
    private const SORTABLE = ['code', 'name', 'created_at'];

    private const RULES = [
        'code' => 'required|string|max:30',
        'name' => 'required|string|max:160',
        // Exact-10-digits — same convention as every other phone field in
        // this codebase (VehicleController, SalesExecutiveController).
        'phone' => 'required|string|digits:10',
        'licenseNumber' => 'nullable|string|max:40',
        'notes' => 'nullable|string|max:1000',
        'isActive' => 'nullable|bool',
        // Login credentials — both optional. A driver with neither is a
        // profile-only record (assignable to plans, no account).
        'email' => 'nullable|email|max:191',
        'password' => 'nullable|string|min:8|max:200',
    ];

    /**
     * Same shape as RULES minus `password` — a Driver's password is only
     * ever set at creation time here, never silently changed by a generic
     * PATCH, matching SalesExecutiveController's own separation (its
     * update() never accepts a password either; resetPassword() is a
     * distinct, deliberate action). Phase 5A does not add an equivalent
     * reset endpoint for Driver — out of this phase's approved route list.
     */
    private const UPDATE_RULES = [
        'code' => 'nullable|string|max:30',
        'name' => 'nullable|string|max:160',
        'phone' => 'nullable|string|digits:10',
        'licenseNumber' => 'nullable|string|max:40',
        'notes' => 'nullable|string|max:1000',
        'isActive' => 'nullable|bool',
        'email' => 'nullable|email|max:191',
    ];

    private const TRIMMED = ['code', 'name', 'phone', 'licenseNumber', 'notes'];

    public function index(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'code');

        $where = ['d.tenant_id = :tenant', 'd.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()];

        if ($query->search !== '') {
            $where[] = '(d.code LIKE :s0 OR d.name LIKE :s1 OR d.phone LIKE :s2)';
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
        }

        if ($request->query('isActive') !== null) {
            $where[] = 'd.is_active = :active';
            $params['active'] = $request->query('isActive') === 'true' ? 1 : 0;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM drivers d WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT d.*, u.email AS user_email, u.status AS user_status, u.last_login_at
                   FROM drivers d
                   LEFT JOIN users u ON u.id = d.user_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('d'), $query->perPage, $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    /** Lightweight list for the Vehicle Plan Create/Edit driver picker. */
    public function options(Request $request): never
    {
        $rows = Database::select(
            'SELECT id, code, name, phone, license_number
               FROM drivers
              WHERE tenant_id = :tenant AND deleted_at IS NULL AND is_active = 1
              ORDER BY name ASC LIMIT 500',
            ['tenant' => Auth::tenantId()]
        );

        Response::json(Presenter::rows($rows));
    }

    public function show(Request $request, array $params): never
    {
        Response::json($this->present($this->find($params['id'])));
    }

    public function store(Request $request): never
    {
        $data = $this->normalize(Validator::validate($request->all(), self::RULES));
        $this->assertRequiredAfterTrim($data);
        $this->assertUniqueCode($data['code'], null);

        $driverId = Uuid::v4();
        $tenantId = Auth::tenantId();

        Database::transaction(function () use ($data, $driverId, $tenantId): void {
            $userId = null;

            if (($data['password'] ?? '') !== '') {
                $userId = Uuid::v4();

                Database::insert('users', [
                    'id' => $userId,
                    'tenant_id' => $tenantId,
                    'name' => $data['name'],
                    'email' => ($data['email'] ?? '') !== '' ? strtolower($data['email']) : null,
                    'phone' => $data['phone'],
                    'password_hash' => password_hash($data['password'], PASSWORD_BCRYPT),
                    'role' => 'DRIVER',
                    'status' => 'ACTIVE',
                    // Same single-use administrator-set password rule every
                    // other employee login follows.
                    'must_change_password' => 1,
                ]);
            }

            Database::insert('drivers', [
                'id' => $driverId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'code' => $data['code'],
                'name' => $data['name'],
                'phone' => $data['phone'],
                'license_number' => $data['licenseNumber'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_active' => array_key_exists('isActive', $data) ? (int) $data['isActive'] : 1,
            ]);
        });

        Audit::record('created', 'driver', $driverId, 'Driver ' . $data['name'] . ' created');

        Response::created($this->present($this->find($driverId)));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        $rules = array_intersect_key(self::UPDATE_RULES, $request->all());
        $data = $this->normalize(Validator::validate($request->all(), $rules));
        $this->assertRequiredAfterTrim($data, $existing);

        if (isset($data['code'])) {
            $this->assertUniqueCode($data['code'], $existing['id']);
        }

        Database::transaction(function () use ($existing, $data): void {
            if ($existing['user_id'] !== null) {
                $userFields = [];
                foreach (['name' => 'name', 'phone' => 'phone'] as $key => $column) {
                    if (array_key_exists($key, $data)) {
                        $userFields[$column] = $data[$key];
                    }
                }
                if (array_key_exists('email', $data)) {
                    $userFields['email'] = $data['email'] !== '' ? strtolower($data['email']) : null;
                }
                if ($userFields !== []) {
                    Database::update('users', $userFields, 'id = :id', ['id' => $existing['user_id']]);
                }

                // Deactivating the profile must also stop the login, or the
                // person keeps working with a "deactivated" account — same
                // rule SalesExecutiveController::update() applies.
                if (array_key_exists('isActive', $data) && !$data['isActive']) {
                    Database::update('users', ['status' => 'SUSPENDED'], 'id = :id', ['id' => $existing['user_id']]);
                } elseif (!empty($data['isActive'])) {
                    Database::update('users', ['status' => 'ACTIVE'], 'id = :id', ['id' => $existing['user_id']]);
                }
            }

            $driverFields = [];
            foreach ([
                'code' => 'code', 'name' => 'name', 'phone' => 'phone',
                'licenseNumber' => 'license_number', 'notes' => 'notes', 'isActive' => 'is_active',
            ] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $driverFields[$column] = is_bool($data[$key]) ? (int) $data[$key] : $data[$key];
                }
            }

            if ($driverFields !== []) {
                Database::update('drivers', $driverFields, 'id = :id AND tenant_id = :tenant',
                    ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
            }
        });

        Audit::record('updated', 'driver', $existing['id'], 'Driver ' . $existing['name'] . ' updated');

        Response::json($this->present($this->find($existing['id'])));
    }

    /**
     * Admin-initiated password reset — mirrors
     * SalesExecutiveController::resetPassword() exactly (same validation,
     * same password_hash()/PASSWORD_BCRYPT convention, same refresh_tokens
     * revocation, same audit shape). The one Driver-specific addition is
     * the profile-only guard below: unlike a Sales Executive (always has a
     * user row), `drivers.user_id` is nullable, so a Driver created
     * without login access has nothing here to reset.
     *
     * Session invalidation matches the existing, established pattern used
     * by both this reference implementation and
     * AuthController::changePassword(): every refresh_tokens row is
     * revoked, but an already-issued access token remains valid for up to
     * its own 15-minute TTL (Auth::requireRole() re-checks user.status per
     * request, not session freshness, except for AuthController's
     * SINGLE_DEVICE_ROLES — SALES_EXECUTIVE/RETAILER — which DRIVER is not
     * part of). Deliberately not widened here: adding DRIVER to
     * SINGLE_DEVICE_ROLES or introducing a token-versioning scheme would
     * change every Driver login app-wide, not just this reset action — a
     * materially larger change than this endpoint's own scope. The
     * bounded residual window is identical to what SalesExecutive resets
     * and every self-service password change already accept today, not a
     * new or wider gap.
     *
     * Does not touch drivers.is_active or users.status — a reset never
     * reactivates a suspended/inactive account by itself.
     */
    public function resetPassword(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        if ($existing['user_id'] === null) {
            throw HttpException::businessRule(
                'password',
                'This driver has no login account to reset. Give them login access first by adding an email and password.'
            );
        }

        $data = Validator::validate($request->all(), ['password' => 'required|string|min:8|max:200']);

        Database::transaction(function () use ($existing, $data): void {
            Database::update('users', [
                'password_hash' => password_hash($data['password'], PASSWORD_BCRYPT),
                'must_change_password' => 1,
            ], 'id = :id', ['id' => $existing['user_id']]);

            // Every existing session is dropped: an administrative reset is
            // what happens when an account is believed to be compromised.
            Database::update('refresh_tokens', ['revoked_at' => Clock::utc()],
                'user_id = :uid AND revoked_at IS NULL', ['uid' => $existing['user_id']]);
        });

        Audit::record('password_reset', 'driver', $existing['id'], 'Password reset by administrator');

        Response::json(['message' => 'Password reset. They must change it at next sign-in.']);
    }

    public function destroy(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);

        /*
         * Soft delete only — a vehicle_plans row may already reference this
         * driver via driver_id (ON DELETE SET NULL is the structural
         * safety net, not the primary mechanism) and, more importantly,
         * every plan's own driver_name/driver_phone snapshot must remain
         * exactly as it was regardless of what happens to this row. Code is
         * released via the same del:{id8}:{original} mangle
         * VehicleController/SalesExecutiveController already use, so it can
         * be reused by a future driver.
         */
        Database::transaction(function () use ($existing): void {
            Database::update('drivers', [
                'deleted_at' => Clock::utc(),
                'is_active' => 0,
                'code' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['code'],
            ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

            if ($existing['user_id'] !== null) {
                Database::update('users', ['status' => 'SUSPENDED', 'deleted_at' => Clock::utc()],
                    'id = :id', ['id' => $existing['user_id']]);
            }
        });

        Audit::record('deleted', 'driver', $existing['id'], 'Driver ' . $existing['name'] . ' removed');

        Response::noContent();
    }

    // -----------------------------------------------------------------

    private function find(string $id): array
    {
        $row = Database::selectOne(
            'SELECT d.*, u.email AS user_email, u.status AS user_status, u.last_login_at
               FROM drivers d
               LEFT JOIN users u ON u.id = d.user_id
              WHERE d.id = :id AND d.tenant_id = :tenant AND d.deleted_at IS NULL',
            ['id' => $id, 'tenant' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Driver');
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

    /** Validator's `required` runs before trimming — a single-space code/name must not reach the database once trimmed to empty. */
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

        $phone = $data['phone'] ?? $existing['phone'] ?? null;
        if ($phone === '') {
            throw HttpException::validation(['phone' => ['Phone is required.']]);
        }
    }

    /** Same pre-check-then-DB-index-backstop shape as VehicleController::assertUnique(). */
    private function assertUniqueCode(string $code, ?string $excludeId): void
    {
        $sql = 'SELECT 1 FROM drivers WHERE tenant_id = :tenant AND code = :code AND deleted_at IS NULL';
        $params = ['tenant' => Auth::tenantId(), 'code' => $code];

        if ($excludeId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeId;
        }

        if (Database::scalar($sql, $params) !== null) {
            $message = 'That driver code is already in use.';
            throw new HttpException('CONFLICT', $message, 409, ['code' => [$message]]);
        }
    }

    private function present(array $row): array
    {
        return [
            'id' => $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'phone' => $row['phone'],
            'licenseNumber' => $row['license_number'] ?? null,
            'notes' => $row['notes'] ?? null,
            'isActive' => (bool) $row['is_active'],
            'userId' => $row['user_id'] ?? null,
            'user' => $row['user_id'] === null ? null : [
                'id' => $row['user_id'],
                'email' => $row['user_email'] ?? null,
                'status' => $row['user_status'] ?? null,
                'lastLoginAt' => $row['last_login_at'] ?? null,
            ],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }
}
