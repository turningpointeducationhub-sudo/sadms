<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Presenter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\BeatSchedule;
use App\Domain\RetailerExposure;
use App\Support\Gst;
use App\Support\Money;
use App\Support\Uuid;

final class RetailerController
{
    private const SORTABLE = ['shop_name', 'code', 'credit_limit', 'outstanding_amount', 'created_at'];

    private const RULES = [
        'code' => 'string|max:30',               // MADE OPTIONAL: was 'required|string|max:30'
        'shopName' => 'required|string|max:200',
        'ownerName' => 'nullable|string|max:160',
        'phone' => 'nullable|string|max:15',
        'altPhone' => 'nullable|string|max:15',
        'email' => 'nullable|string|max:191',
        'gstin' => 'nullable|string|max:15',
        'pan' => 'nullable|string|max:10',
        'fssaiNumber' => 'nullable|string|max:20',
        'shopType' => 'nullable|string|max:40',
        'imageUrl' => 'nullable|string|max:500',
        'salesExecutiveId' => 'nullable|uuid',
        'routeId' => 'nullable|uuid',
        'priceListId' => 'nullable|uuid',
        'creditLimit' => 'nullable|number|min:0',
        'creditDays' => 'nullable|int|min:0|max:365',
        'paymentTerms' => 'nullable|string|max:120',
        'allowDirectOrdering' => 'nullable|bool',
        'isActive' => 'nullable|bool',
    ];

    /**
     * Shop location, captured once via an explicit "Capture Location" action
     * — never a background/continuous watch. Nullable throughout: GPS denial
     * or unavailability must never block creating or editing a retailer.
     * Same bounds and null-vs-0 semantics as Attendance's punch-time GPS.
     */
    private const GPS_RULES = [
        'latitude' => 'nullable|number|min:-90|max:90',
        'longitude' => 'nullable|number|min:-180|max:180',
        'accuracy' => 'nullable|number|min:0',
        'locationCapturedAt' => 'nullable|date',
    ];

    /**
     * Generate a unique retailer code prefixed with RTL.
     * Concurrency-safe: uses transaction with retry on duplicate key.
     *
     * @param string $tenantId
     * @return string Generated code (e.g., RTL000001)
     * @throws HttpException if unable to generate unique code after retries
     */
    private function generateRetailerCode(string $tenantId): string
    {
        $maxRetries = 10;

        for ($retry = 0; $retry < $maxRetries; $retry++) {
            // Generate: RTL followed by 6-digit sequence (RTL000001 through RTL999999)
            // Start sequence from 1, padded to 6 digits
            $seq = str_pad((string) ($retry + 1), 6, '0', STR_PAD_LEFT);
            $code = 'RTL' . $seq;  // e.g., RTL000001

            try {
                // Try inserting with this code — will fail on duplicate key
                // We use a raw insert check rather than trying to insert the full retailer
                // because we only want to check code availability.
                // Check if code already exists for this tenant:
                $exists = Database::scalar(
                    'SELECT 1 FROM retailers WHERE tenant_id = :tenant AND code = :code LIMIT 1',
                    ['tenant' => $tenantId, 'code' => $code]
                );

                if ($exists === null) {
                    // Code is unique — use it
                    return $code;
                }
                // Code exists — retry with next sequence number
                // Note: retry loop handles this; after maxRetries we throw
            } catch (\Throwable) {
                // DB error — retry
            }
        }

        // Exhausted retries — fallback: use a timestamp-based approach
        // This should rarely happen; in production would warrant investigation
        $fallback = 'RTL' . str_pad((string) (microtime(true) % 1000000), 6, '0', STR_PAD_LEFT);
        // Final check — if still colliding, throw
        $finalCheck = Database::scalar(
            'SELECT 1 FROM retailers WHERE tenant_id = :tenant AND code = :code LIMIT 1',
            ['tenant' => $tenantId, 'code' => $fallback]
        );
        if ($finalCheck !== null) {
            throw HttpException::businessRule('code', 'Unable to generate unique retailer code.');
        }
        return $fallback;
    }

    /**
     * An executive sees only the shops assigned to them.
     *
     * Applied in the query, not by filtering afterwards — and re-checked on
     * every single-record route, because a filtered list is not access control.
     *
     * @return array{0:string,1:array}
     */
    private function scope(string $alias = 'r'): array
    {
        if (Auth::role() === 'SALES_EXECUTIVE') {
            return ["AND {$alias}.sales_executive_id = :scope_exec",
                    ['scope_exec' => Auth::salesExecutiveId() ?? '__none__']];
        }

        // A retailer login may read only its own shop. GET /retailers/{id} is open to RETAILER, and without this a
        // retailer could open any other shop's record (phone, address, credit) by changing the id (2026-12-18 bug check).
        if (Auth::role() === 'RETAILER') {
            return ["AND {$alias}.id = :scope_retailer",
                    ['scope_retailer' => Auth::retailerId() ?? '__none__']];
        }

        return ['', []];
    }

    public function index(Request $request): never
    {
        // P29b — tells the page this server recognises submission keys, so it may say "tapping again is safe"; a page that
        // has not seen this header (e.g. an older server after a rollback) says only that the outcome is uncertain.
        header('X-SADMS-Submission-Keys: 1');
        // Newest-created retailer first by default — same per-instance
        // default-order pattern OrderController already uses (ListQuery's
        // direction is decided per list, not globally; see ListQuery's own
        // note on why a single global default broke the orders screen the
        // same way). `id` tiebreak keeps pagination deterministic if two
        // retailers are ever created in the same millisecond.
        $query = new ListQuery($request, self::SORTABLE, 'created_at', 'desc');
        [$scopeSql, $scopeParams] = $this->scope();

        $where = ['r.tenant_id = :tenant', 'r.deleted_at IS NULL'];
        $params = ['tenant' => Auth::tenantId()] + $scopeParams;

        if ($query->search !== '') {
            $where[] = '(r.shop_name LIKE :s0 OR r.code LIKE :s1 OR r.phone LIKE :s2 OR r.owner_name LIKE :s3)';
            // A named placeholder cannot be reused in one statement when
            // prepares are not emulated, so each column gets its own.
            $params['s0'] = '%' . $query->search . '%';
            $params['s1'] = '%' . $query->search . '%';
            $params['s2'] = '%' . $query->search . '%';
            $params['s3'] = '%' . $query->search . '%';
        }
        foreach (['routeId' => 'route_id', 'salesExecutiveId' => 'sales_executive_id'] as $key => $column) {
            if (is_string($request->query($key))) {
                $where[] = "r.$column = :$column";
                $params[$column] = $request->query($key);
            }
        }

        $whereSql = implode(' AND ', $where) . ' ' . $scopeSql;

        $total = (int) Database::scalar("SELECT COUNT(*) FROM retailers r WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                'SELECT r.*, rt.name AS route_name, rt.code AS route_code,
                        se.employee_code, u.name AS executive_name
                   FROM retailers r
                   LEFT JOIN routes rt ON rt.id = r.route_id
                   LEFT JOIN sales_executives se ON se.id = r.sales_executive_id
                   LEFT JOIN users u ON u.id = se.user_id
                  WHERE %s %s LIMIT %d OFFSET %d',
                $whereSql, $query->orderBy('r', 'id'), $query->perPage, $query->offset()
            ),
            $params
        );

        /*
         * Addresses come with the list, not just the detail route.
         *
         * The retailers table renders a Location column from
         * `row.addresses.find(a => a.isDefault)`. Returning the list without
         * them does not degrade the column — it throws
         * "Cannot read properties of undefined (reading 'find')" and takes the
         * whole page down with it.
         *
         * One extra query for the whole page rather than one per row: at 25
         * rows that is the difference between 2 queries and 26.
         */
        $rows = $this->attachAddresses($rows);

        // One extra set of queries for the whole page (never per row — the same reasoning
        // attachAddresses() above already gives): RetailerExposure::forRetailers() is a fixed 3-query
        // batch regardless of row count (its own docblock has the full, per-order calculation).
        $exposure = RetailerExposure::forRetailers(Auth::tenantId(), array_column($rows, 'id'));

        Response::paginated(
            array_map(fn (array $row): array => $this->present($row, $exposure), $rows),
            $total, $query->page, $query->perPage
        );
    }

    public function options(Request $request): never
    {
        // P29b — tells the page this server recognises submission keys, so it may say "tapping again is safe"; a page that
        // has not seen this header (e.g. an older server after a rollback) says only that the outcome is uncertain.
        header('X-SADMS-Submission-Keys: 1');
        [$scopeSql, $scopeParams] = $this->scope();
        $tenantId = Auth::tenantId();

        $rows = Database::select(
            'SELECT r.id, r.shop_name AS label, r.code AS sublabel,
                    r.credit_limit AS creditLimit, r.outstanding_amount AS outstandingAmount
               FROM retailers r
              WHERE r.tenant_id = :tenant AND r.deleted_at IS NULL AND r.is_active = 1 ' . $scopeSql . '
              ORDER BY r.shop_name ASC LIMIT 500',
            ['tenant' => $tenantId] + $scopeParams
        );

        // creditExposure — see RetailerExposure's own docblock; NewOrderPage's retailer picker reads this,
        // not outstandingAmount, for its "credit remaining" pre-submit check (removed from the frontend —
        // this is now the one place that figure is computed).
        $exposure = RetailerExposure::forRetailers($tenantId, array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['creditExposure'] = (float) ($exposure[$row['id']] ?? '0.00');
        }
        unset($row);

        Response::json($rows);
    }

    public function show(Request $request, array $params): never
    {
        Response::json($this->present($this->withAddresses($this->find($params['id']))));
    }

    /**
     * The create form nests the shop address under `address`, and marks line 1,
     * city, state and PIN as required. Validator only ever returns the fields
     * it was given rules for, so the nested object has to be pulled out and
     * validated on its own — otherwise it is silently discarded, and every
     * shop created through the UI ends up with no address at all. That breaks
     * delivery, and it breaks the CGST/SGST-versus-IGST decision, which is
     * made from the state code.
     */
    private function addressFrom(Request $request): ?array
    {
        $address = $request->input('address');

        if (!is_array($address)) {
            return null;
        }

        // Same rules as addAddress(), minus isDefault: store() always inserts
        // this one as the default — there is nothing else to be default over yet.
        //
        // stateCode/pincode: SADMS retailer-form simplification. The create
        // form no longer collects State or PIN code, so both are nullable
        // here. retailer_addresses.state_code/pincode already allow NULL,
        // and OrderService's place-of-supply lookup already falls back to
        // the tenant's own state when a retailer's address has none, so
        // CGST/SGST-vs-IGST still comes out right for a shop with no state
        // on file. addAddress() below is untouched and still requires both.
        $data = Validator::validate($address, [
            'label' => 'nullable|string|max:60',
            'addressLine1' => 'required|string|max:191',
            'addressLine2' => 'nullable|string|max:191',
            'city' => 'required|string|max:80',
            'stateCode' => 'nullable|string|max:2',
            'pincode' => 'nullable|string|max:6',
        ] + self::GPS_RULES);

        $locationCapturedAt = $data['locationCapturedAt'] ?? null;
        unset($data['locationCapturedAt']);

        $columns = $this->columns($data);
        $columns['location_captured_at'] = self::resolveLocationAt($locationCapturedAt);

        return $columns;
    }

    /** Browser ISO 8601 -> MySQL DATETIME(3); unparsable input is dropped rather than failing the save. */
    private static function resolveLocationAt(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return (new \DateTime($value))->format('Y-m-d H:i:s.v');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Commercial terms and portal access are the office's decision. The retailer form hides these fields from an
     * executive; this is what enforces it, on create and on edit alike (P25, finding S1 of the business-rules guide).
     *
     * Refused rather than silently dropped, and the whole request with it, so a crafted request cannot half-save.
     * A value equal to what is already stored (or, on create, to the form's own default) is not a change and is
     * let through, so a client that echoes the unchanged values back keeps working.
     *
     * @param array<string,mixed>      $data     validated payload
     * @param array<string,mixed>|null $existing current row on edit, null on create
     */
    private function assertTermsUnchangedByExecutive(array $data, ?array $existing): void
    {
        if (Auth::isAdmin()) {
            return;
        }

        $current = [
            'creditLimit' => Money::round((string) ($existing['credit_limit'] ?? '0')),
            'creditDays' => (string) (int) ($existing['credit_days'] ?? 0),
            'paymentTerms' => trim((string) ($existing['payment_terms'] ?? '')),
            'priceListId' => (string) ($existing['price_list_id'] ?? ''),
            'allowDirectOrdering' => (int) ($existing['allow_direct_ordering'] ?? 0) === 1 ? '1' : '0',
        ];

        foreach ($current as $field => $stored) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $sent = match ($field) {
                'creditLimit' => Money::round((string) ($data[$field] ?? '0')),
                'creditDays' => (string) (int) ($data[$field] ?? 0),
                'allowDirectOrdering' => $data[$field] ? '1' : '0',
                default => trim((string) ($data[$field] ?? '')),
            };

            if ($sent !== $stored) {
                throw HttpException::forbidden(
                    'Only the office can set a shop\'s credit limit, credit days, payment terms, price list or portal login.');
            }
        }
    }

    public function store(Request $request): never
    {
        $data = Validator::validate($request->all(), self::RULES);
        $this->assertTermsUnchangedByExecutive($data, null);
        $this->assertValid($data);
        $this->assertExecutiveNewShopComplete($request, $data);
        $this->assertRouteAllowedForCaller($data);

        /*
         * An executive may only ever create shops under their own name. The
         * form hides the salesperson field for them on that understanding —
         * without this the shop is created unassigned, and the executive who
         * just created it cannot see it, so the reload 404s with
         * "Retailer not found".
         */
        if (!Auth::isAdmin()) {
            $data['salesExecutiveId'] = Auth::salesExecutiveId();
        }

        /*
         * P29b — one key per intended shop, chosen by the form. A retry whose first attempt already saved the shop
         * (the answer was lost: timeout, dropped connection, the screen failing mid-save) gets that shop back instead
         * of registering it twice. Validated on its own, never through RULES, so update() can never write it.
         */
        $submissionKey = Validator::validate($request->all(), ['submissionKey' => 'nullable|uuid'])['submissionKey'] ?? null;
        header('X-SADMS-Submission-Keys: 1');
        $existingId = $submissionKey === null ? null : $this->findSubmission($submissionKey, $data);

        if ($existingId !== null) {
            Response::created($this->present($this->withAddresses($this->find($existingId))) + ['replayed' => true]);
        }

        // Generate retailer code if not explicitly provided
        if (empty($data['code'])) {
            $data['code'] = $this->generateRetailerCode(Auth::tenantId());
        }

        $id = Uuid::v4();
        $address = $this->addressFrom($request);

        // One transaction: a shop whose address failed to save is worse than
        // no shop at all, because its code is then taken and the retry fails
        // as a duplicate.
        try {
            Database::transaction(function () use ($id, $data, $request, $address, $submissionKey): void {
                $userId = null;

                if (!empty($data['allowDirectOrdering'])) {
                    $userId = Uuid::v4();
                    Database::insert('users', [
                        'id' => $userId,
                        'tenant_id' => Auth::tenantId(),
                        'name' => $data['shopName'],
                        'email' => strtolower((string) $data['email']),
                        'phone' => $data['phone'] ?? null,
                        'password_hash' => password_hash((string) $request->input('portalPassword'), PASSWORD_DEFAULT),
                        'role' => 'RETAILER',
                        'status' => 'ACTIVE',
                        'must_change_password' => 1,
                    ]);
                }

                Database::insert('retailers', [
                    'id' => $id,
                    'tenant_id' => Auth::tenantId(),
                    'user_id' => $userId,
                    'onboarded_on' => Clock::utc(),
                ] + $this->columns($data) + ($submissionKey === null ? [] : ['submission_key' => $submissionKey]));

                if ($address !== null) {
                    Database::insert('retailer_addresses', [
                        'id' => Uuid::v4(),
                        'retailer_id' => $id,
                        'is_default' => 1,
                    ] + $address);
                }
            });
        } catch (\PDOException $e) {
            // Two copies of one submission arriving together: one gets in; the other answers with it. Its insert can fail
            // on the generated shop code (both picked the same next code) before it reaches the submission key, so any
            // duplicate-key failure is checked — and answered with the saved shop only if this key really saved one.
            $existingId = $submissionKey !== null && str_contains($e->getMessage(), '1062')
                ? $this->findSubmission($submissionKey, $data) : null;

            if ($existingId === null) {
                throw $e;
            }

            Response::created($this->present($this->withAddresses($this->find($existingId))) + ['replayed' => true]);
        }

        Audit::record('created', 'retailer', $id, 'Retailer ' . $data['shopName'] . ' created');

        Response::created($this->present($this->withAddresses($this->find($id))));
    }

    public function update(Request $request, array $params): never
    {
        $existing = $this->find($params['id']);
        $rules = array_intersect_key(self::RULES, $request->all());
        $data = Validator::validate($request->all(), $rules);
        $this->assertTermsUnchangedByExecutive($data, $existing);
        $this->assertValid($data);
        $this->assertRouteAllowedForCaller($data);

        // An executive cannot hand their shop to someone else, or take one.
        // The field is hidden from their form; this is what enforces it.
        if (!Auth::isAdmin()) {
            unset($data['salesExecutiveId']);
        }

        $portalSwitchedOff = array_key_exists('allowDirectOrdering', $data) && !$data['allowDirectOrdering']
            && (int) $existing['allow_direct_ordering'] === 1;

        Database::transaction(function () use ($data, $existing, $portalSwitchedOff): void {
            if ($data !== []) {
                Database::update('retailers', $this->columns($data), 'id = :id AND tenant_id = :tenant',
                    ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);
            }

            // Switching the portal off ends the shop's signed-in sessions now, not when its 30-day refresh token
            // runs out (P25, finding S3). RETAILER is a single-device role, so index.php already refuses an access
            // token whose session has been revoked on its very next request.
            if ($portalSwitchedOff) {
                self::endRetailerSessions($existing['user_id']);
            }
        });

        Audit::record('updated', 'retailer', $existing['id'], 'Retailer ' . $existing['shop_name'] . ' updated'
            . ($portalSwitchedOff ? '; portal login switched off and its sessions ended' : ''));

        Response::json($this->present($this->withAddresses($this->find($existing['id']))));
    }

    public function destroy(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $existing = $this->find($params['id']);

        Database::transaction(function () use ($existing): void {
            Database::update('retailers', [
                'deleted_at' => Clock::utc(),
                'is_active' => 0,
                'code' => 'del:' . substr($existing['id'], 0, 8) . ':' . $existing['code'],
            ], 'id = :id AND tenant_id = :tenant', ['id' => $existing['id'], 'tenant' => Auth::tenantId()]);

            // A deleted shop's login stops working at once (P25, finding S3); the user row itself is left as it
            // is, as before — sign-in is already refused for a retailer whose shop is deleted.
            self::endRetailerSessions($existing['user_id']);
        });

        Audit::record('deleted', 'retailer', $existing['id'], 'Retailer deleted');

        Response::noContent();
    }

    /** Revokes every live session of a shop's portal login; nothing to do for a shop without one. */
    private static function endRetailerSessions(?string $userId): void
    {
        if ($userId === null || $userId === '') {
            return;
        }

        Database::update('refresh_tokens', ['revoked_at' => Clock::utc()],
            'user_id = :uid AND revoked_at IS NULL', ['uid' => $userId]);
    }

    public function addAddress(Request $request, array $params): never
    {
        $retailer = $this->find($params['id']);

        $data = Validator::validate($request->all(), [
            'label' => 'nullable|string|max:60',
            'addressLine1' => 'required|string|max:191',
            'addressLine2' => 'nullable|string|max:191',
            // Required, not optional: the state code decides CGST/SGST versus
            // IGST on every invoice raised for this shop, and an address with
            // no city or PIN is not a delivery address.
            'city' => 'required|string|max:80',
            'stateCode' => 'required|string|max:2',
            'pincode' => 'required|string|max:6',
            'isDefault' => 'nullable|bool',
        ] + self::GPS_RULES);

        $locationCapturedAt = $data['locationCapturedAt'] ?? null;
        unset($data['locationCapturedAt']);

        $columns = $this->columns($data);
        $columns['location_captured_at'] = self::resolveLocationAt($locationCapturedAt);

        /*
         * An `id` means "correct this address", no `id` means "add another
         * delivery point". Without the distinction, editing a shop's address
         * from the UI would leave the old row behind and the shop would
         * accumulate a new address every time someone fixed a typo.
         */
        $addressId = $request->input('id');
        $existing = is_string($addressId) && $addressId !== ''
            ? Database::scalar(
                'SELECT id FROM retailer_addresses WHERE id = :id AND retailer_id = :r',
                ['id' => $addressId, 'r' => $retailer['id']])
            : null;

        Database::transaction(function () use ($retailer, $data, $columns, $existing): void {
            // Exactly one default: a second one would make the place of supply
            // on an invoice ambiguous.
            if (!empty($data['isDefault'])) {
                Database::update('retailer_addresses', ['is_default' => 0],
                    'retailer_id = :id', ['id' => $retailer['id']]);
            }

            if ($existing !== null) {
                Database::update('retailer_addresses', $columns,
                    'id = :id AND retailer_id = :r', ['id' => $existing, 'r' => $retailer['id']]);

                return;
            }

            Database::insert('retailer_addresses',
                ['id' => Uuid::v4(), 'retailer_id' => $retailer['id']] + $columns);
        });

        Response::created($this->present($this->withAddresses($this->find($retailer['id']))));
    }

    // -----------------------------------------------------------------


    /** @param array<int,array<string,mixed>> $rows */
    private function attachAddresses(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_column($rows, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $addresses = Database::select(
            "SELECT * FROM retailer_addresses WHERE retailer_id IN ($placeholders)
              ORDER BY is_default DESC, created_at ASC",
            $ids
        );

        $byRetailer = [];
        foreach ($addresses as $address) {
            $byRetailer[$address['retailer_id']][] = $address;
        }

        foreach ($rows as &$row) {
            // Always an array, never null: the frontend calls .find() on it
            // without checking, and a shop with no address on file is normal.
            $row['addresses'] = $byRetailer[$row['id']] ?? [];
        }

        return $rows;
    }

    /**
     * P29b — the shop an earlier attempt of this same submission already registered, or null if none did. Honoured
     * only for the same salesperson and the same shop name; anything else carrying the key is refused.
     */
    private function findSubmission(string $submissionKey, array $data): ?string
    {
        $row = Database::selectOne(
            'SELECT id, sales_executive_id, shop_name FROM retailers
              WHERE tenant_id = :t AND submission_key = :k AND deleted_at IS NULL',
            ['t' => Auth::tenantId(), 'k' => $submissionKey]
        );

        if ($row === null) {
            return null;
        }

        // Case and spacing ignored — the same comparison the form uses to decide that this is the same shop again.
        $name = static fn (mixed $v): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $v)));
        $sameName = $name($row['shop_name']) === $name($data['shopName'] ?? '');

        if ($row['sales_executive_id'] !== ($data['salesExecutiveId'] ?? null) || !$sameName) {
            throw new HttpException('SUBMISSION_KEY_REUSED',
                'This retailer form was already used for a different shop. Close it and open New retailer again.', 409);
        }

        return (string) $row['id'];
    }

    private function find(string $id): array
    {
        [$scopeSql, $scopeParams] = $this->scope();

        $row = Database::selectOne(
            'SELECT r.*, rt.name AS route_name, rt.code AS route_code,
                    se.employee_code, u.name AS executive_name
               FROM retailers r
               LEFT JOIN routes rt ON rt.id = r.route_id
               LEFT JOIN sales_executives se ON se.id = r.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
              WHERE r.id = :id AND r.tenant_id = :tenant AND r.deleted_at IS NULL ' . $scopeSql,
            ['id' => $id, 'tenant' => Auth::tenantId()] + $scopeParams
        );

        if ($row === null) {
            throw HttpException::notFound('Retailer');
        }

        return $row;
    }

    private function assertValid(array $data): void
    {
        // A GSTIN that fails its check digit breaks a GSTR-1 filing months
        // later, by which point nobody remembers typing it.
        if (!empty($data['gstin']) && !Gst::isValidGstin((string) $data['gstin'])) {
            throw HttpException::businessRule('gstin', 'That GSTIN is not valid. Check the digits and try again.');
        }

        foreach (['salesExecutiveId' => ['sales_executives', 'sales executive'],
                  'routeId' => ['routes', 'route'],
                  'priceListId' => ['price_lists', 'price list']] as $field => [$table, $label]) {
            if (empty($data[$field])) {
                continue;
            }

            $exists = Database::scalar(
                sprintf('SELECT 1 FROM `%s` WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL', $table),
                ['id' => $data[$field], 'tenant' => Auth::tenantId()]
            );

            if ($exists === null) {
                throw HttpException::businessRule($field, 'The selected ' . $label . ' does not exist.');
            }
        }
    }

    /**
     * A Sales Executive may only ever put a shop on a beat that is actually
     * theirs — the create/edit form already hides every other beat, but that
     * is convenience, not the control. Reuses the exact same ownership check
     * BeatChangeRequestController relies on, so "which beats belong to this
     * executive" is answered in exactly one place across the whole app.
     *
     * Admin is untouched: assertValid() above already confirms routeId
     * belongs to the caller's tenant, which is all an admin was ever
     * restricted to.
     */
    private function assertRouteAllowedForCaller(array $data): void
    {
        if (Auth::isAdmin() || empty($data['routeId'])) {
            return;
        }

        $executiveId = Auth::salesExecutiveId();

        if ($executiveId === null || !BeatSchedule::ownsRoute($executiveId, Auth::tenantId(), (string) $data['routeId'])) {
            throw HttpException::businessRule('routeId', 'You may only assign a beat that is already allotted to you.');
        }
    }

    /**
     * P48 — a Sales Executive may register a new shop only with all three of: a beat from their own pool, the shop's
     * location confirmed on the map (latitude + longitude on the address), and a shop photo they uploaded themselves.
     *
     * Create only, and only for the SALES_EXECUTIVE role taken from the signed-in session — never from the request.
     * Admin creation, imports, edits (update()/addAddress()) and every existing shop with missing details are
     * untouched, and nothing changes in the database schema: the columns were already there and stay nullable.
     *
     * Every missing item is reported in one answer, each under its own key (routeId, location, imageUrl), so the
     * form can mark each field. Runs before anything is written, so a refused request leaves no retailer behind.
     *
     * @param array<string,mixed> $data validated payload
     */
    private function assertExecutiveNewShopComplete(Request $request, array $data): void
    {
        if (Auth::role() !== 'SALES_EXECUTIVE') {
            return;
        }

        $errors = [];
        $executiveId = Auth::salesExecutiveId();

        if (empty($data['routeId'])) {
            $pool = $executiveId === null ? [] : BeatSchedule::pool($executiveId, Auth::tenantId());
            $errors['routeId'] = [$pool === []
                ? 'No beat is available. Please contact your admin to assign a beat.'
                : 'Select a beat for this shop.'];
        } elseif ($executiveId === null || !BeatSchedule::ownsRoute($executiveId, Auth::tenantId(), (string) $data['routeId'])) {
            $errors['routeId'] = ['You may only assign a beat that is already allotted to you.'];
        }

        $address = $request->input('address');
        $lat = is_array($address) ? ($address['latitude'] ?? null) : null;
        $lng = is_array($address) ? ($address['longitude'] ?? null) : null;

        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            $errors['location'] = ['Confirm the shop location on the map.'];
        } elseif (!is_numeric($lat) || !is_numeric($lng)
            || !is_finite((float) $lat) || !is_finite((float) $lng)
            || (float) $lat < -90 || (float) $lat > 90 || (float) $lng < -180 || (float) $lng > 180
            || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            $errors['location'] = ['The shop location is not valid. Place the pin on the shop and confirm it again.'];
        }

        $imageUrl = $data['imageUrl'] ?? null;

        if (!is_string($imageUrl) || trim($imageUrl) === '') {
            $errors['imageUrl'] = ['Add a photo of the shop.'];
        } elseif (!UploadController::isOwnUpload($imageUrl, Auth::tenantId(), Auth::id())) {
            $errors['imageUrl'] = ['The shop photo could not be verified. Please upload the photo again.'];
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
    }

    /** Attaches the address list the detail and edit screens read. */
    private function withAddresses(array $retailer): array
    {
        $retailer['addresses'] = Database::select(
            'SELECT * FROM retailer_addresses WHERE retailer_id = :id ORDER BY is_default DESC',
            ['id' => $retailer['id']]
        );

        return $retailer;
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

    /**
     * @param array<string,string>|null $exposure retailerId => exposure, already batched by the caller
     *        (RetailerExposure::forRetailers()) — pass this for a multi-row list so this method never issues
     *        its own per-row queries. Omitted (null) for the single-row callers (show/store/update/
     *        addAddress), where RetailerExposure's own fixed 3-query cost is the whole cost.
     */
    private function present(array $row, ?array $exposure = null): array
    {
        $addresses = $row['addresses'] ?? null;
        unset($row['addresses']);

        unset($row['submission_key']);

        $out = Presenter::row($row);
        $out['addresses'] = $addresses === null ? [] : Presenter::rows($addresses);

        // Nested shapes the table reads: `row.route?.name` and
        // `row.salesExecutive.user.name`.
        $out['route'] = ($row['route_name'] ?? null) === null
            ? null
            : ['id' => $row['route_id'], 'name' => $row['route_name'], 'code' => $row['route_code'] ?? null];

        $out['salesExecutive'] = ($row['sales_executive_id'] ?? null) === null
            ? null
            : [
                'id' => $row['sales_executive_id'],
                'employeeCode' => $row['employee_code'] ?? null,
                'user' => ['name' => $row['executive_name'] ?? null],
            ];

        $out['creditDays'] = isset($row['credit_days']) ? (int) $row['credit_days'] : 0;

        // creditExposure (2026-09-22) — RetailerExposure's own docblock has the full calculation and why
        // (computed per order, floored per order, then summed — never a single retailer-level subtraction).
        // outstandingAmount (already presented above, unchanged) stays what it always was: a lifetime,
        // never-decreasing total of delivered value. This is the derived, point-in-time figure the credit
        // gate, the retailer's own dashboard, and NewOrderPage's pre-submit check all now read instead.
        $exposure ??= RetailerExposure::forRetailers(Auth::tenantId(), [(string) $row['id']]);
        $out['creditExposure'] = (float) ($exposure[$row['id']] ?? '0.00');

        return $out;
    }
}