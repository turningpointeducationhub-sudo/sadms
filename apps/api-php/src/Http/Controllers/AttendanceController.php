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
use App\Domain\BeatSchedule;
use App\Support\Clock;
use App\Support\ImageType;
use App\Support\Uuid;

/**
 * Daily field attendance for sales executives.
 *
 * A punch is a physical claim, so the identity behind it is never taken from
 * the payload — it comes from Auth::salesExecutiveId(), which the front
 * controller resolved from the signed session. The selfie is stored through
 * the same pipeline as any other upload (magic-byte detection, UUID name,
 * non-executable directory), and "one record per executive per business day"
 * is enforced by the uq_attendance_unique key, with the friendly message
 * raised before MySQL ever has to speak.
 *
 * Times follow the house clock rule: created_at stays UTC via column
 * defaults, while attendance_date and the punch TIMEs are the IST wall clock
 * the distributor's day actually runs on.
 */
final class AttendanceController
{
    private const MAX_SELFIE_BYTES = 5 * 1024 * 1024;

    /** History sorting allow-list; everything else falls back to date. */
    private const SORTABLE = ['attendance_date', 'status', 'created_at'];

    /** Target assignment: only these fields ever reach the database. */
    private const TARGET_RULES = [
        'employeeId' => 'required|uuid',
        'targetDate' => 'required|date',
        'targetText' => 'required|string|max:2000',
        'targetValue' => 'nullable|number|min:0',
    ];

    /**
     * GPS is optional at the validator level so a client without a fix never
     * blocks the punch itself. Nullable + explicit min/max is what keeps a
     * genuine (0, 0) reading distinct from "not sent" — the validator only
     * treats null/'' as missing, never the number zero.
     */
    private const GPS_RULES = [
        'latitude' => 'nullable|number|min:-90|max:90',
        'longitude' => 'nullable|number|min:-180|max:180',
        'accuracy' => 'nullable|number|min:0',
        'location_timestamp' => 'nullable|date',
    ];

    /**
     * The executive's own KG/Litres target for today, set at punch-in.
     *
     * Independent of `daily_targets` (the administrator's free-text target)
     * and of `targets` (the incentive engine's period/metric figures) — this
     * is a third, separate concept that neither of those tables should ever
     * be touched to support.
     */
    private const SELF_TARGET_RULES = [
        'selfTargetKg' => 'nullable|number|min:0',
        'selfTargetLitres' => 'nullable|number|min:0',
    ];

    /** What was actually done, set at punch-out against the punch-in target above. */
    private const ACHIEVEMENT_RULES = [
        'achievedKg' => 'nullable|number|min:0',
        'achievedLitres' => 'nullable|number|min:0',
    ];

    // ---- Employee ----------------------------------------------------------

    /**
     * Today's attendance and assigned target.
     *
     * An executive always sees their own day. An administrator may pass
     * ?employeeId to inspect one executive's day; without it they get their
     * own (absent) row rather than a tenant-wide surprise.
     */
    public function today(Request $request): never
    {
        $executiveId = self::resolveExecutiveId($request);

        $attendance = Database::selectOne(
            'SELECT a.*, se.employee_code, u.name AS employee_name,
                    se.monthly_target
               FROM attendance_records a
               JOIN sales_executives se ON se.id = a.sales_executive_id
               JOIN users u             ON u.id  = se.user_id
              WHERE a.tenant_id = :tenant
                AND a.sales_executive_id = :exec
                AND a.attendance_date = :date
                AND a.deleted_at IS NULL
              LIMIT 1',
            [
                'tenant' => Auth::tenantId(),
                'exec' => $executiveId,
                'date' => Clock::businessDate('Y-m-d'),
            ]
        );

        $target = Database::selectOne(
            'SELECT t.*, au.name AS assigned_by_name
               FROM daily_targets t
               LEFT JOIN users au ON au.id = t.assigned_by
              WHERE t.tenant_id = :tenant
                AND t.sales_executive_id = :exec
                AND t.target_date = :date
                AND t.deleted_at IS NULL
              LIMIT 1',
            [
                'tenant' => Auth::tenantId(),
                'exec' => $executiveId,
                'date' => Clock::businessDate('Y-m-d'),
            ]
        );

        $tenantId = Auth::tenantId();
        $weekday = (int) Clock::businessDate('N');
        $todaysBeats = BeatSchedule::forWeekday($executiveId, $tenantId, $weekday);
        $defaultBeat = BeatSchedule::defaultForWeekday($executiveId, $tenantId, $weekday);

        // The active beat lives on today's attendance row itself — there is
        // nothing to look up once $attendance is null (not punched in yet).
        $activeBeat = null;
        if ($attendance !== null && $attendance['active_route_id'] !== null) {
            $activeBeat = Database::selectOne(
                'SELECT r.id, r.name, r.code, a.name AS area_name
                   FROM routes r LEFT JOIN areas a ON a.id = r.area_id
                  WHERE r.id = :id AND r.tenant_id = :tenant AND r.deleted_at IS NULL',
                ['id' => $attendance['active_route_id'], 'tenant' => $tenantId]
            );
        }

        Response::json([
            'businessDate' => Clock::businessDate('Y-m-d'),
            'attendance' => $attendance === null ? null : $this->present($attendance),
            'target' => $target === null ? null : Presenter::row($target),
            'todaysBeats' => Presenter::rows($todaysBeats),
            'defaultBeat' => $defaultBeat === null ? null : Presenter::row($defaultBeat),
            'activeBeat' => $activeBeat === null ? null : Presenter::row($activeBeat),
        ]);
    }

    /**
     * Punch in: requires today's selfie, creates the single daily record.
     */
    public function punchIn(Request $request): never
    {
        $executiveId = self::requireOwnExecutiveId();

        // Punch-in is multipart (selfie), so the GPS and self-target fields
        // arrive in $_POST alongside it — same reasoning as punchOut's
        // targetCompleted/remarks.
        $gps = Validator::validate($_POST ?: $request->all(), self::GPS_RULES + self::SELF_TARGET_RULES);
        $locationAt = self::resolveLocationAt($gps['location_timestamp'] ?? null);

        $existing = Database::selectOne(
            'SELECT id FROM attendance_records
              WHERE tenant_id = :tenant AND sales_executive_id = :exec
                AND attendance_date = :date AND deleted_at IS NULL',
            [
                'tenant' => Auth::tenantId(),
                'exec' => $executiveId,
                'date' => Clock::businessDate('Y-m-d'),
            ]
        );

        if ($existing !== null) {
            throw HttpException::conflict('You have already punched in today.');
        }

        $selfiePath = $this->storeSelfie($_FILES['selfie'] ?? null, 'Punch-in');

        // Resolved once, before the transaction — it only reads
        // sales_executive_routes, which nothing here is mutating. Null when
        // today has no beat, or more than one with no chosen default: never
        // guessed, an admin must configure it rather than the punch silently
        // picking one.
        $defaultBeat = BeatSchedule::defaultToday($executiveId, Auth::tenantId());

        try {
            Database::transaction(static function () use ($executiveId, $selfiePath, $gps, $locationAt, $defaultBeat): void {
                // The lock narrows the double-submit window; the unique key is
                // what actually guarantees it.
                $raced = Database::selectOne(
                    'SELECT id FROM attendance_records
                      WHERE tenant_id = :tenant AND sales_executive_id = :exec
                        AND attendance_date = :date AND deleted_at IS NULL
                      FOR UPDATE',
                    [
                        'tenant' => Auth::tenantId(),
                        'exec' => $executiveId,
                        'date' => Clock::businessDate('Y-m-d'),
                    ]
                );

                if ($raced !== null) {
                    throw HttpException::conflict('You have already punched in today.');
                }

                Database::insert('attendance_records', [
                    'id' => Uuid::v4(),
                    'tenant_id' => Auth::tenantId(),
                    'sales_executive_id' => $executiveId,
                    'attendance_date' => Clock::businessDate('Y-m-d'),
                    'punch_in_time' => Clock::businessDate('H:i:s'),
                    'punch_in_selfie' => $selfiePath,
                    'punch_in_latitude' => $gps['latitude'] ?? null,
                    'punch_in_longitude' => $gps['longitude'] ?? null,
                    'punch_in_accuracy' => $gps['accuracy'] ?? null,
                    'punch_in_location_at' => $locationAt,
                    'self_target_kg' => $gps['selfTargetKg'] ?? null,
                    'self_target_volume_ltr' => $gps['selfTargetLitres'] ?? null,
                    'active_route_id' => $defaultBeat['id'] ?? null,
                    'target_completed' => 0,
                    'status' => 'PUNCHED_IN',
                    'created_at' => Clock::utc(),
                    'updated_at' => Clock::utc(),
                ]);
            });
        } catch (\PDOException $e) {
            // Two requests raced past the SELECT and the unique key fired.
            if (str_contains($e->getMessage(), '1062')) {
                throw HttpException::conflict('You have already punched in today.');
            }

            throw $e;
        }

        $record = Database::selectOne(
            'SELECT * FROM attendance_records
              WHERE tenant_id = :tenant AND sales_executive_id = :exec
                AND attendance_date = :date AND deleted_at IS NULL',
            [
                'tenant' => Auth::tenantId(),
                'exec' => $executiveId,
                'date' => Clock::businessDate('Y-m-d'),
            ]
        );

        Audit::record('punch_in', 'attendance', $record['id'] ?? null,
            sprintf('Punched in at %s IST', Clock::businessDate('H:i:s')));

        Response::created([
            'attendance' => $record === null ? null : $this->present($record),
            'message' => 'Punch in recorded.',
        ]);
    }

    /**
     * Punch out: second selfie, target verdict, optional remarks; closes the
     * record and computes the working duration.
     */
    public function punchOut(Request $request): never
    {
        $executiveId = self::requireOwnExecutiveId();

        // Punch-out is multipart (selfie), so the fields arrive in $_POST.
        // Request::$body only falls back to that superglobal when php://input
        // parses as JSON — an empty multipart stream yields [], losing the
        // fields. Reading $_POST here keeps the shared Request class untouched.
        $input = Validator::validate($_POST ?: $request->all(), self::GPS_RULES + self::ACHIEVEMENT_RULES + [
            'targetCompleted' => 'required|bool',
            'remarks' => 'nullable|string|max:500',
        ]);
        $locationAt = self::resolveLocationAt($input['location_timestamp'] ?? null);

        // Friendly pre-checks before any work happens.
        $record = Database::selectOne(
            'SELECT id, punch_in_time, punch_out_time FROM attendance_records
              WHERE tenant_id = :tenant AND sales_executive_id = :exec
                AND attendance_date = :date AND deleted_at IS NULL',
            [
                'tenant' => Auth::tenantId(),
                'exec' => $executiveId,
                'date' => Clock::businessDate('Y-m-d'),
            ]
        );

        if ($record === null || $record['punch_in_time'] === null) {
            throw HttpException::businessRule('attendance', 'No punch-in found for today. Punch in first.');
        }

        if ($record['punch_out_time'] !== null) {
            throw HttpException::conflict('You have already punched out today.');
        }

        $durationSeconds = self::durationSeconds((string) $record['punch_in_time']);
        $selfiePath = $this->storeSelfie($_FILES['selfie'] ?? null, 'Punch-out');
        $punchOutTime = Clock::businessDate('H:i:s');

        // The punch_out_time IS NULL predicate is the real duplicate guard:
        // if two requests raced past the pre-check, only the first UPDATE
        // matches a row; the loser updates nothing and reports the conflict.
        $updated = Database::update(
            'attendance_records',
            [
                'punch_out_time' => $punchOutTime,
                'punch_out_selfie' => $selfiePath,
                'punch_out_latitude' => $input['latitude'] ?? null,
                'punch_out_longitude' => $input['longitude'] ?? null,
                'punch_out_accuracy' => $input['accuracy'] ?? null,
                'punch_out_location_at' => $locationAt,
                'target_completed' => $input['targetCompleted'] ? 1 : 0,
                'remarks' => $input['remarks'],
                'achieved_kg' => $input['achievedKg'] ?? null,
                'achieved_volume_ltr' => $input['achievedLitres'] ?? null,
                'working_duration' => gmdate('H:i:s', $durationSeconds),
                'status' => 'PUNCHED_OUT',
                'updated_at' => Clock::utc(),
            ],
            'id = :id AND tenant_id = :tenant AND punch_out_time IS NULL',
            ['id' => (string) $record['id'], 'tenant' => Auth::tenantId()],
        );

        if ($updated < 1) {
            throw HttpException::conflict('You have already punched out today.');
        }

        Audit::record('punch_out', 'attendance', (string) $record['id'],
            sprintf('Punched out at %s IST after %s', $punchOutTime, gmdate('H:i', $durationSeconds)));

        // Re-read the full row rather than reassembling it from $input: the
        // self-target half of the verdict was set back at punch-in and never
        // touched here, so only the row itself has both halves together.
        $updatedRecord = Database::selectOne(
            'SELECT * FROM attendance_records WHERE id = :id AND tenant_id = :tenant',
            ['id' => (string) $record['id'], 'tenant' => Auth::tenantId()]
        );

        Response::json([
            'punchOutTime' => $punchOutTime,
            'workingDuration' => gmdate('H:i:s', $durationSeconds),
            'workingDurationLabel' => self::durationLabel($durationSeconds),
            'attendance' => $updatedRecord === null ? null : $this->present($updatedRecord),
            'message' => 'Punch out recorded.',
        ]);
    }

    /**
     * Attendance history. An executive sees only their own rows; an
     * administrator may filter with ?employeeId plus ?from/?to dates.
     */
    public function history(Request $request): never
    {
        $query = new ListQuery($request, self::SORTABLE, 'attendance_date', 'desc');

        $filters = Validator::validate($request->queryAll(), [
            'employeeId' => 'nullable|uuid',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        [$scopeSql, $params] = self::historyScope($filters['employeeId'] ?? null);
        $where = ["a.tenant_id = :tenant", 'a.deleted_at IS NULL', $scopeSql];
        $params['tenant'] = Auth::tenantId();

        if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
            $where[] = 'a.attendance_date >= :from';
            $params['from'] = date('Y-m-d', strtotime((string) $filters['from']));
        }
        if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
            $where[] = 'a.attendance_date <= :to';
            $params['to'] = date('Y-m-d', strtotime((string) $filters['to']));
        }

        $whereSql = implode(' AND ', array_filter($where, fn($c) => $c !== ''));
        $total = (int) Database::scalar("SELECT COUNT(*) FROM attendance_records a WHERE $whereSql", $params);

        $rows = Database::select(
            sprintf(
                "SELECT a.id, a.tenant_id, a.sales_executive_id, a.attendance_date,
                        a.punch_in_time, a.punch_in_selfie,
                        a.punch_in_latitude, a.punch_in_longitude, a.punch_in_accuracy,
                        a.punch_out_time, a.punch_out_selfie,
                        a.punch_out_latitude, a.punch_out_longitude, a.punch_out_accuracy,
                        a.target_completed, a.working_duration,
                        a.self_target_kg, a.self_target_volume_ltr,
                        a.achieved_kg, a.achieved_volume_ltr,
                        a.status, a.remarks, a.created_at,
                        se.employee_code, u.name AS employee_name
                   FROM attendance_records a
                   JOIN sales_executives se ON se.id = a.sales_executive_id
                   JOIN users u             ON u.id  = se.user_id
                  WHERE %s %s LIMIT %d OFFSET %d",
                $whereSql,
                $query->orderBy('a'),
                $query->perPage,
                $query->offset()
            ),
            $params
        );

        Response::paginated(array_map([$this, 'present'], $rows), $total, $query->page, $query->perPage);
    }

    // ---- Administrator -----------------------------------------------------

    /**
     * Assign (or rewrite) an executive's daily target.
     *
     * One row per executive per day is the schema's unique key, so an
     * "update" is the same dialog resubmitted: the upsert below revives a
     * soft-deleted row rather than fighting the key with a second insert.
     */
    public function assignTarget(Request $request): never
    {
        $input = Validator::validate($request->all(), self::TARGET_RULES);

        $targetDate = date('Y-m-d', strtotime((string) $input['targetDate']));
        $targetValue = ($input['targetValue'] ?? null) === '' ? null : $input['targetValue'] ?? null;

        $executive = Database::selectOne(
            'SELECT id FROM sales_executives
              WHERE id = :id AND tenant_id = :tenant AND deleted_at IS NULL',
            ['id' => $input['employeeId'], 'tenant' => Auth::tenantId()]
        );

        if ($executive === null) {
            throw HttpException::notFound('Sales executive');
        }

        $existing = Database::selectOne(
            'SELECT id, deleted_at FROM daily_targets
              WHERE tenant_id = :tenant AND sales_executive_id = :exec AND target_date = :date',
            ['tenant' => Auth::tenantId(), 'exec' => $input['employeeId'], 'date' => $targetDate]
        );

        if ($existing === null) {
            Database::insert('daily_targets', [
                'id' => Uuid::v4(),
                'tenant_id' => Auth::tenantId(),
                'sales_executive_id' => $input['employeeId'],
                'target_date' => $targetDate,
                'target_text' => $input['targetText'],
                'target_value' => $targetValue,
                'assigned_by' => Auth::id(),
                'assigned_at' => Clock::utc(),
                'created_at' => Clock::utc(),
                'updated_at' => Clock::utc(),
            ]);
            $action = 'target_assigned';
        } else {
            Database::update(
                'daily_targets',
                [
                    'target_text' => $input['targetText'],
                    'target_value' => $targetValue,
                    'assigned_by' => Auth::id(),
                    'assigned_at' => Clock::utc(),
                    'deleted_at' => null,
                    'updated_at' => Clock::utc(),
                ],
                'id = :id AND tenant_id = :tenant',
                ['id' => (string) $existing['id'], 'tenant' => Auth::tenantId()]
            );
            $action = 'target_updated';
        }

        Audit::record($action, 'daily_target', $existing['id'] ?? null,
            sprintf('Daily target for %s (%s)', $targetDate, mb_substr((string) $input['targetText'], 0, 80)));

        $row = Database::selectOne(
            'SELECT t.*, au.name AS assigned_by_name
               FROM daily_targets t
               LEFT JOIN users au ON au.id = t.assigned_by
              WHERE t.tenant_id = :tenant AND t.sales_executive_id = :exec AND t.target_date = :date',
            ['tenant' => Auth::tenantId(), 'exec' => $input['employeeId'], 'date' => $targetDate]
        );

        Response::created([
            'target' => $row === null ? null : Presenter::row($row),
            'message' => 'Target saved.',
        ]);
    }

    // ---- Internals ---------------------------------------------------------

    /**
     * The executive whose day is being asked about.
     *
     * Executives are pinned to themselves; an administrator may name another
     * executive explicitly. Anything else is refused before a query runs.
     */
    private static function resolveExecutiveId(Request $request): string
    {
        if (Auth::role() === 'SALES_EXECUTIVE') {
            return self::requireOwnExecutiveId();
        }

        if (Auth::isAdmin()) {
            $employeeId = $request->query('employeeId');

            return is_string($employeeId) && $employeeId !== ''
                ? $employeeId
                : throw HttpException::validation(
                    ['employeeId' => ['Employee is required.']],
                );
        }

        throw HttpException::forbidden('Attendance applies to sales executives.');
    }

    /** The caller's own sales_executives.id — never a client-supplied value. */
    private static function requireOwnExecutiveId(): string
    {
        $executiveId = Auth::salesExecutiveId();

        if (!is_string($executiveId) || $executiveId === '') {
            throw HttpException::forbidden('Your account is not linked to a sales executive profile.');
        }

        return $executiveId;
    }

    /**
     * Row-level history scope as a WHERE fragment plus bindings.
     *
     * Returned WITHOUT a leading AND — callers splice it into a joined list.
     * Every reference is alias-qualified: unqualified, `sales_executive_id`
     * exists on both joined tables and MySQL rejects the query outright.
     *
     * @return array{0:string,1:array<string,string>}
     */
    private static function historyScope(?string $employeeId): array
    {
        if (Auth::isAdmin()) {
            if (is_string($employeeId) && $employeeId !== '') {
                return ['a.sales_executive_id = :employee', ['employee' => $employeeId]];
            }

            return ['', []];
        }

        return ['a.sales_executive_id = :own', ['own' => self::requireOwnExecutiveId()]];
    }

    /**
     * Seconds between an IST punch-in TIME and now, overnight-safe: a shift
     * crossing midnight produces a punch-out earlier than its punch-in, so
     * the negative difference wraps forward a day.
     */
    private static function durationSeconds(string $punchInTime): int
    {
        $in = strtotime(Clock::businessDate('Y-m-d') . ' ' . $punchInTime . ' Asia/Kolkata');
        $now = strtotime(Clock::businessDate('Y-m-d H:i:s') . ' Asia/Kolkata');
        $diff = $now - $in;

        if ($diff < 0) {
            $diff += 86400;
        }

        return max(0, $diff);
    }

    /** Browser ISO 8601 -> MySQL DATETIME(3); unparsable input is dropped rather than failing the punch. */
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

    private static function durationLabel(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0 ? sprintf('%dh %dm', $hours, $minutes) : sprintf('%dm', $minutes);
    }

    /**
     * Validate and store a punch selfie; returns the path stored in DB.
     *
     * Same pipeline as UploadController: PHP error codes, is_uploaded_file,
     * magic bytes over client MIME, UUID + detected extension under a
     * date-sharded, non-executable directory. Nothing here trusts the client.
     */
    private function storeSelfie(mixed $file, string $stage): string
    {
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw HttpException::businessRule('selfie', ucfirst($stage) . ' selfie is required.');
        }

        // PHP's own limits fire before ours, so they need their own message.
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw HttpException::businessRule('selfie', 'That selfie is larger than 5 MB. Retake it and try again.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw HttpException::businessRule('selfie', 'That selfie could not be read. Retake it and try again.');
        }

        if ((int) ($file['size'] ?? 0) <= 0) {
            throw HttpException::businessRule('selfie', 'That selfie is empty. Retake it and try again.');
        }

        if ((int) $file['size'] > self::MAX_SELFIE_BYTES) {
            throw HttpException::businessRule('selfie', 'That selfie is larger than 5 MB. Retake it and try again.');
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw HttpException::businessRule('selfie', 'That selfie could not be verified.');
        }

        // The decisive check: what the file IS beats what it was named.
        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 32);
        $detected = ImageType::detect($head);

        if ($detected === null) {
            throw HttpException::businessRule('selfie',
                'That file is not a readable image. Supported formats are ' . ImageType::ACCEPTED_LABELS . '.');
        }

        $folder = 'attendance/' . Clock::businessDate('Y/m');
        $directory = self::uploadRoot() . '/' . $folder;

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the selfie upload directory.');
        }

        $key = $folder . '/' . Uuid::v4() . '.' . $detected['ext'];
        $path = self::uploadRoot() . '/' . $key;

        if (!move_uploaded_file($file['tmp_name'], $path)) {
            throw new \RuntimeException('Could not store the uploaded selfie.');
        }

        chmod($path, 0644);
        self::shrinkIfNeeded($path, $detected['mime']);

        Audit::record('uploaded', 'attendance_selfie', $key,
            sprintf('Stored %s selfie (%d KB)', strtolower($stage), (int) round((int) $file['size'] / 1024)));

        // resolveImageUrl() joins this onto the API base; Apache maps
        // /api/v1/uploads/* back to the uploads directory.
        return '/uploads/' . $key;
    }

    /**
     * Cap camera output at 1080px wide when GD can read the format.
     *
     * Best-effort by design: a missing extension or an unsupported source is
     * logged and skipped — the original file is already safely stored, so a
     * cosmetic resize must not be able to fail the punch itself.
     */
    private static function shrinkIfNeeded(string $path, string $mime): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            return;
        }

        $info = @getimagesize($path);

        if ($info === false || $info[0] <= 1080) {
            return;
        }

        try {
            $source = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($path),
                'image/png' => @imagecreatefrompng($path),
                default => null,
            };

            if ($source === false || $source === null) {
                return;
            }

            $width = 1080;
            $height = (int) max(1, round($info[1] * (1080 / $info[0])));
            $resized = imagecreatetruecolor($width, $height);

            if ($mime === 'image/png') {
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
            }

            imagecopyresampled($resized, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);

            if ($mime === 'image/jpeg') {
                imagejpeg($resized, $path, 85);
            } else {
                imagepng($resized, $path, 6);
            }

            imagedestroy($source);
            imagedestroy($resized);
            chmod($path, 0644);
        } catch (\Throwable $e) {
            error_log('[Attendance:selfie-resize] ' . $e->getMessage());
        }
    }

    /**
     * The uploads directory inside whatever this deployment calls its web
     * root — same settlement rule as UploadController.
     */
    private static function uploadRoot(): string
    {
        if (defined('APP_PUBLIC_DIR')) {
            return APP_PUBLIC_DIR . '/uploads';
        }

        $base = dirname(__DIR__, 3);

        foreach (['public_html', 'public'] as $candidate) {
            if (is_dir($base . '/' . $candidate)) {
                return $base . '/' . $candidate . '/uploads';
            }
        }

        return $base . '/public/uploads';
    }

    /** Database row -> JSON the React app reads. */
    private function present(array $row): array
    {
        $out = Presenter::row($row);

        // PDO hands TINYINT(1) back as "0"/"1"; the UI binds this to a switch.
        $out['targetCompleted'] = (bool) ($row['target_completed'] ?? 0);
        $out['selfTargetAchieved'] = self::selfTargetAchieved($row);

        return $out;
    }

    /**
     * Whether the executive's own KG/Litres target was met — computed here,
     * from the stored target and achieved figures, and never accepted as a
     * client-supplied verdict. The same rule that already governs whose
     * punch this is applies to whether it succeeded: the server decides.
     *
     * null means "not applicable": either neither unit was configured at
     * punch-in, or the day is not punched out yet — there is nothing to
     * have achieved or missed until the executive has actually reported
     * what they did. Judging mid-day against an unset "achieved" of zero
     * would read as a false "target missed" to someone still out on their
     * beat. When only one unit was set, only that unit is compared; when
     * both were set, both must be met.
     */
    private static function selfTargetAchieved(array $row): ?bool
    {
        $kgTarget = $row['self_target_kg'] ?? null;
        $litresTarget = $row['self_target_volume_ltr'] ?? null;

        if ($kgTarget === null && $litresTarget === null) {
            return null;
        }

        if (($row['punch_out_time'] ?? null) === null) {
            return null;
        }

        $kgMet = $kgTarget === null || (float) ($row['achieved_kg'] ?? 0) >= (float) $kgTarget;
        $litresMet = $litresTarget === null
            || (float) ($row['achieved_volume_ltr'] ?? 0) >= (float) $litresTarget;

        return $kgMet && $litresMet;
    }
}
