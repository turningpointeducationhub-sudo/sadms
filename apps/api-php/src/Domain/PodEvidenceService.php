<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\PodImageProcessor;
use App\Support\Uuid;

/**
 * Proof of Delivery evidence — Vehicle Planning Phase 6E1 (storage,
 * metadata, staging/finalization, and authorized viewing ONLY; no Driver
 * capture UI, no Admin review UI — those are later phases).
 *
 * Entirely separate from DriverPortalService, on purpose. This class never
 * calls OrderService, never calls VehiclePlanService's completion/dispatch
 * methods, never writes to vehicle_plans/orders/delivery_events, and never
 * touches DriverPortalService's four delivery-write methods — the ONLY
 * relationship to that file is reading the `eventId`/exact-identity
 * guarantees its Phase 6E1 response extension now provides, plus a fresh,
 * independent, read-only re-derivation of the same ownership checks
 * (assertActiveDriver/plan/order scoping) that file's private methods
 * already enforce for delivery WRITES — duplicated rather than reused,
 * because those methods are private and because duplicating a handful of
 * read-only SELECTs is the established precedent in this codebase for
 * avoiding coupling to a protected file (see isTransientDeadlock()'s own
 * doc comment on both DriverPortalService and VehiclePlanService).
 *
 * ---------------------------------------------------------------------
 * Exact event identity (why evidence never attaches ambiguously)
 *
 * Every stage() call requires an EXACT `delivery_event_id`, never merely a
 * `planId`/`orderId` pair with an implicit "most recent event" resolved
 * behind the scenes. Two safe ways a caller obtains that exact id:
 *
 *   1. The immediate `eventId` field DriverPortalService::deliverOrder()/
 *      failOrder()/skipOrder() now return (Phase 6E1's own narrow response
 *      extension) — the common case, evidence captured in the same flow as
 *      the delivery action itself.
 *   2. For DELIVERED evidence attached LATER (after the app was closed, a
 *      different device, or genuine post-completion recovery) —
 *      resolveDeliveredEventId() below, which is safe ONLY for DELIVERED
 *      because a single order can have at most one DELIVERED row (enforced
 *      procedurally by every write path in DriverPortalService, verified
 *      by this phase's own audit) — this method asserts that invariant
 *      rather than trusting it, and refuses to guess if it is ever
 *      violated. FAILED/SKIPPED have NO safe late-resolution path — a
 *      single order can legitimately collect multiple FAILED/SKIPPED rows
 *      over repeated attempts, so only route (1) is ever safe for
 *      EXCEPTION_PHOTO. This is a genuine, documented V1 limitation, not
 *      an oversight: exception-photo evidence for an attempt whose exact
 *      event id was never captured client-side cannot be safely attached
 *      after the fact.
 *
 * Both routes end the same way: an exact `delivery_event_id`, fully
 * re-verified server-side (tenant/plan/order/driver/event-type) before a
 * single byte is processed, let alone stored.
 */
final class PodEvidenceService
{
    /** Documented, small V1 caps — see this phase's own audit, Section 3. */
    public const MAX_DELIVERY_PHOTOS = 3;
    public const MAX_EXCEPTION_PHOTOS = 1;

    private const ATTACHABLE_EVENT_TYPES = ['DELIVERED', 'FAILED', 'SKIPPED'];

    /** @var array<string,list<string>> evidenceType => compatible delivery_events.event_type values */
    private const COMPATIBLE_EVENT_TYPES = [
        'DELIVERY_PHOTO' => ['DELIVERED'],
        'SIGNATURE' => ['DELIVERED'],
        'EXCEPTION_PHOTO' => ['FAILED', 'SKIPPED'],
    ];

    private const RESERVE_MAX_ATTEMPTS = 3;

    // =======================================================================
    // TESTING-ONLY fault injection — Vehicle Planning Phase 6E1 Safety Gate.
    //
    // Exists solely so test_delivery6e1_failure_recovery.php can prove the
    // "successful X, then Y fails" recovery properties writeToStorage()/
    // stage()/attemptAttach() are DESIGNED around, without needing to
    // actually trigger a real disk-full condition or kill the process mid-
    // syscall, neither of which a test can reliably arrange. It changes no
    // application logic — every instrumented line still runs its real
    // operation first; this only ever forces the SAME failure branch that
    // operation's own genuine failure already takes.
    //
    // Inert by construction on every real request: $testFailAt starts and
    // stays null unless a test explicitly calls TESTING_ONLY_failAt(), and
    // firing it once automatically disarms it again, so a forgotten arm
    // can never leak into a later, unrelated call within the same process.
    // No HTTP route, controller, or client input can ever reach this.
    // =======================================================================

    private static ?string $testFailAt = null;

    /** TESTING ONLY. Never call this from application code or a controller. */
    public static function TESTING_ONLY_failAt(?string $point): void
    {
        self::$testFailAt = $point;
    }

    private static function testFailureArmed(string $point): bool
    {
        if (self::$testFailAt === $point) {
            self::$testFailAt = null; // single-shot — see the class comment above

            return true;
        }

        return false;
    }

    // =======================================================================
    // Staging — process + persist a file, independent of any delivery write.
    // =======================================================================

    /**
     * @return array<string,mixed> the public evidence DTO (see present())
     */
    public static function stage(
        string $planId,
        string $orderId,
        string $deliveryEventId,
        string $evidenceType,
        string $uploadToken,
        string $rawBytes,
    ): array {
        self::assertValidEvidenceType($evidenceType);

        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        self::assertOwnedEligiblePlan($planId, $driver['id'], $tenantId);
        self::assertOrderMembership($planId, $orderId);
        $event = self::assertEventAssociation($deliveryEventId, $planId, $orderId, $driver['id'], $tenantId, $evidenceType);

        // Cheap, decode-free hash of exactly what arrived — used only to
        // bind this request's fingerprint, never as the stored evidence
        // hash (that is computed from the PROCESSED output below, once we
        // know it, and is a different column entirely).
        $rawSha256 = hash('sha256', $rawBytes);
        $fingerprint = self::buildFingerprint([
            'tenantId' => $tenantId, 'planId' => $planId, 'orderId' => $orderId,
            'deliveryEventId' => $deliveryEventId, 'evidenceType' => $evidenceType,
            'uploadToken' => $uploadToken, 'rawSha256' => $rawSha256,
        ]);

        $existing = self::findByUploadToken($tenantId, $uploadToken);
        if ($existing !== null) {
            if (!hash_equals($existing['request_fingerprint'], $fingerprint)) {
                throw HttpException::conflict('This upload token was already used for a different request.');
            }

            if ($existing['status'] !== 'PENDING_UPLOAD') {
                // Genuine retry of an already-processed upload — idempotent,
                // no reprocessing, no second file write.
                return self::present($existing);
            }
        } else {
            self::assertUnderCap($deliveryEventId, $evidenceType);
        }

        // The actual validation/decode/re-encode/EXIF-strip pass — see
        // PodImageProcessor's own doc comment. Nothing is reserved or
        // written to disk before this succeeds.
        $processed = PodImageProcessor::process($rawBytes, $evidenceType);

        $row = $existing ?? self::reserve(
            $tenantId, $orderId, $evidenceType, $uploadToken, $fingerprint,
            $processed, $driver, $deliveryEventId
        );

        self::writeToStorage($row['storage_key'], $processed['bytes'], $processed['byteSize'], $row['sha256']);

        if (self::testFailureArmed('before_staged_update')) {
            // The file is genuinely, verifiedly on disk at this point —
            // this simulates the DB update itself failing right after.
            // The property under test is that a retry (stage() called
            // again with the same token) recovers cleanly: the row is
            // still PENDING_UPLOAD, the file is already correct, and the
            // idempotent fast path in writeToStorage() skips rewriting it.
            throw new \RuntimeException('TEST INJECTED FAILURE: before_staged_update (file is genuinely on disk already, row still PENDING_UPLOAD).');
        }

        Database::update('pod_evidence', ['status' => 'STAGED'], 'id = :id', ['id' => $row['id']]);
        $row['status'] = 'STAGED';

        Audit::record('pod_evidence_staged', 'delivery_event', $deliveryEventId,
            sprintf('Driver staged %s evidence (%d KB)', strtolower($evidenceType), (int) round($processed['byteSize'] / 1024)));

        return self::present($row);
    }

    /**
     * Short reservation transaction — the DB row commits BEFORE any
     * filesystem write is attempted, so there is no scenario where a
     * transaction rollback needs to undo a file that was already written
     * (see this class's own top-of-file note on why that ordering, not a
     * rollback, is the actual safety mechanism). Retried on a genuine
     * transient deadlock only, exactly like DriverPortalService's own
     * write paths.
     *
     * @param array{bytes:string,mimeType:string,ext:string,byteSize:int} $processed
     */
    private static function reserve(
        string $tenantId, string $orderId, string $evidenceType, string $uploadToken,
        string $fingerprint, array $processed, array $driver, string $deliveryEventId,
    ): array {
        for ($attempt = 1; $attempt <= self::RESERVE_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptReserve(
                    $tenantId, $orderId, $evidenceType, $uploadToken, $fingerprint, $processed, $driver, $deliveryEventId
                );
            } catch (\PDOException $e) {
                if (self::isDuplicateKey($e)) {
                    // Lost a genuine concurrent race for the same upload
                    // token — not an error. The winner's row is the answer;
                    // fetch and use it, matching delivery_events'
                    // idempotency_key UNIQUE KEY's own documented role as
                    // "the race-safe backstop", not merely a check-then-insert.
                    $winner = self::findByUploadToken($tenantId, $uploadToken);
                    if ($winner !== null && hash_equals($winner['request_fingerprint'], $fingerprint)) {
                        return $winner;
                    }

                    throw HttpException::conflict('This upload token was already used for a different request.');
                }

                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::RESERVE_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not save this upload because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        throw HttpException::conflict('Could not save this upload because of a temporary database conflict. Please try again.');
    }

    private static function attemptReserve(
        string $tenantId, string $orderId, string $evidenceType, string $uploadToken,
        string $fingerprint, array $processed, array $driver, string $deliveryEventId,
    ): array {
        $id = Uuid::v4();
        $storageKey = self::newStorageKey($tenantId, $processed['ext']);
        $sha256 = hash('sha256', $processed['bytes']);

        $row = [
            'id' => $id,
            'tenant_id' => $tenantId,
            'delivery_event_id' => $deliveryEventId,
            'order_id' => $orderId,
            'evidence_type' => $evidenceType,
            'status' => 'PENDING_UPLOAD',
            'upload_token' => $uploadToken,
            'request_fingerprint' => $fingerprint,
            'storage_key' => $storageKey,
            'mime_type' => $processed['mimeType'],
            'byte_size' => $processed['byteSize'],
            'sha256' => $sha256,
            'uploaded_by_user_id' => Auth::id(),
        ];

        Database::insert('pod_evidence', $row);

        // Re-selected rather than trusted from the in-memory array above:
        // created_at is a DB-generated default (CURRENT_TIMESTAMP(3)), not
        // a value this code ever sets itself, so the array passed to
        // insert() never actually carries it.
        return Database::selectOne('SELECT * FROM pod_evidence WHERE id = :id', ['id' => $id]);
    }

    private static function writeToStorage(string $storageKey, string $bytes, int $expectedSize, string $expectedSha256): void
    {
        $finalPath = self::absolutePath($storageKey);

        // Idempotent-retry fast path: the file may already be correctly on
        // disk from an earlier attempt whose DB update failed afterward
        // (see this class's top-of-file note) — verify, don't blindly
        // rewrite, but never trust a size/hash match without checking both.
        if (is_file($finalPath)
            && filesize($finalPath) === $expectedSize
            && hash_file('sha256', $finalPath) === $expectedSha256
        ) {
            return;
        }

        $directory = dirname($finalPath);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create the private evidence storage directory.');
        }

        // Temporary file in the SAME destination directory (same
        // filesystem), then an atomic rename — never a partially-written
        // file visible at the final path. A crash or a network drop mid
        // file_put_contents leaves only the .tmp- file behind, never a
        // half-written final file a later read could pick up.
        $tmpPath = $finalPath . '.tmp-' . Uuid::v4();

        $written = @file_put_contents($tmpPath, $bytes, LOCK_EX);
        // The injected case here also unlinks a genuinely-written tmp file,
        // so disk state stays exactly what a real write failure leaves:
        // no tmp file, no final file, row still PENDING_UPLOAD.
        if ($written === false || $written !== strlen($bytes) || self::testFailureArmed('after_temp_write')) {
            @unlink($tmpPath);
            throw new \RuntimeException('Could not write the evidence file to storage (disk full or permissions).');
        }

        if (!@rename($tmpPath, $finalPath)) {
            @unlink($tmpPath);
            throw new \RuntimeException('Could not finalize the evidence file on storage.');
        }

        if (self::testFailureArmed('after_rename')) {
            // Deliberately NOT the same branch as a real rename failure
            // above: the rename here already genuinely succeeded — the
            // file is really at $finalPath now — this simulates a crash/
            // timeout striking immediately AFTER that, before the caller
            // can mark anything STAGED. The property under test is that a
            // RETRY recovers via the idempotent fast path at the top of
            // this method, not that rename itself can be made to fail.
            throw new \RuntimeException('TEST INJECTED FAILURE: after_rename (the file is genuinely on disk already).');
        }

        if (self::testFailureArmed('corrupt_before_hash_verify')) {
            // Corrupts the REAL bytes now sitting at $finalPath so the
            // REAL verification check below organically detects the
            // mismatch and throws its own genuine error — a faithful
            // exercise of that exact code path, not a faked exception.
            file_put_contents($finalPath, 'CORRUPTED-FOR-TEST-' . Uuid::v4());
        }

        // Verified hash/size before the caller is allowed to mark this
        // STAGED — never trust a successful write() call alone.
        if (filesize($finalPath) !== $expectedSize || hash_file('sha256', $finalPath) !== $expectedSha256) {
            throw new \RuntimeException('Stored evidence file failed post-write verification.');
        }
    }

    // =======================================================================
    // Finalize — short attach transaction, idempotent, never touches
    // OrderService or any delivery-write method.
    // =======================================================================

    public static function finalize(string $evidenceId): array
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        $row = self::findOwnEvidence($evidenceId, $tenantId, Auth::id());

        if ($row['status'] === 'ATTACHED') {
            // Idempotent — a retried finalize call after a lost response is
            // a harmless no-op, never a second attach attempt.
            return self::present($row);
        }

        if ($row['status'] !== 'STAGED') {
            throw HttpException::conflict('This evidence has not finished uploading yet. Please try again shortly.');
        }

        // Re-verify the full chain fresh — time may have passed since
        // stage(), and nothing here may be assumed still true. Vehicle
        // Planning Phase 7E3D — the plan is resolved once, deterministically,
        // from this evidence's own linked delivery_event_id (never inferred
        // from order_id alone — see planIdForDeliveryEvent()'s own doc
        // comment for why that inference became ambiguous), and reused for
        // both checks below rather than re-resolved a second time.
        $deliveryEventId = (string) $row['delivery_event_id'];
        $planId = self::planIdForDeliveryEvent($deliveryEventId, $tenantId);

        self::assertOwnedEligiblePlan($planId, $driver['id'], $tenantId);
        self::assertEventAssociation(
            $deliveryEventId, $planId,
            $row['order_id'], $driver['id'], $tenantId, $row['evidence_type']
        );

        $finalPath = self::absolutePath($row['storage_key']);
        if (!is_file($finalPath) || hash_file('sha256', $finalPath) !== $row['sha256']) {
            throw new \RuntimeException('The staged evidence file is missing or no longer matches its recorded hash.');
        }

        $attached = self::attach($row);

        Audit::record('pod_evidence_attached', 'delivery_event', (string) $row['delivery_event_id'],
            sprintf('Driver attached %s evidence', strtolower($row['evidence_type'])));

        return self::present($attached);
    }

    private static function attach(array $row): array
    {
        for ($attempt = 1; $attempt <= self::RESERVE_MAX_ATTEMPTS; $attempt++) {
            try {
                return self::attemptAttach($row);
            } catch (\PDOException $e) {
                if (self::isDuplicateKey($e)) {
                    throw HttpException::conflict('A signature has already been attached to this delivery.');
                }
                if (!self::isTransientDeadlock($e)) {
                    throw $e;
                }
                if ($attempt === self::RESERVE_MAX_ATTEMPTS) {
                    throw HttpException::conflict('Could not attach this evidence because of a temporary database conflict. Please try again.');
                }
                usleep(50_000 * $attempt);
            }
        }

        throw HttpException::conflict('Could not attach this evidence because of a temporary database conflict. Please try again.');
    }

    private static function attemptAttach(array $row): array
    {
        return Database::transaction(function () use ($row): array {
            // Vehicle Planning Phase 6E1 Safety Gate — the deterministic
            // shared lock that makes the count-then-attach below race-safe.
            // delivery_events is the one row every piece of evidence for
            // this event already references, so locking it here serializes
            // every concurrent attach attempt for the SAME event (any
            // evidence type) without a new table or column — the exact
            // "parent row FOR UPDATE" design this gate specified. This is a
            // pure read-lock: no delivery_events column is ever written by
            // this call, and Database::lockRow() is the same primitive
            // every Phase 6B/6D write path already uses for the identical
            // purpose (see DriverPortalService::lockOwnedDispatchedPlan(),
            // VehiclePlanService::attemptDispatch()). A concurrent attach
            // for a DIFFERENT event locks a different row and is entirely
            // unaffected.
            $event = Database::lockRow('delivery_events', $row['delivery_event_id'], $row['tenant_id']);
            if ($event === null) {
                // Cannot happen through any real caller (stage()/finalize()
                // both already verified this exact row exists moments ago),
                // but a locked SELECT that finds nothing is a sign the
                // underlying assumption broke somewhere — fail loudly
                // rather than attach against a row that turned out not to
                // exist.
                throw new \RuntimeException('The delivery event for this evidence could no longer be found.');
            }

            if ($row['evidence_type'] !== 'SIGNATURE') {
                $cap = $row['evidence_type'] === 'DELIVERY_PHOTO' ? self::MAX_DELIVERY_PHOTOS : self::MAX_EXCEPTION_PHOTOS;
                $count = (int) Database::scalar(
                    "SELECT COUNT(*) FROM pod_evidence
                      WHERE delivery_event_id = :e AND evidence_type = :t AND status = 'ATTACHED' AND deleted_at IS NULL",
                    ['e' => $row['delivery_event_id'], 't' => $row['evidence_type']]
                );

                // Race-safe, not merely best-effort, now that the lock
                // above serializes every concurrent attach for this exact
                // event: a second transaction's SELECT COUNT(*) here can
                // only run after the first transaction's own attach has
                // either committed (and is therefore counted) or rolled
                // back (and therefore never was), never interleaved
                // between them. Tested with genuinely concurrent processes
                // in test_delivery6e1_storage_concurrency.php.
                if ($count >= $cap) {
                    throw HttpException::conflict(
                        $row['evidence_type'] === 'DELIVERY_PHOTO'
                            ? 'This delivery already has the maximum number of photos.'
                            : 'This attempt already has a photo attached.'
                    );
                }
            }

            $activeSignatureEventId = $row['evidence_type'] === 'SIGNATURE' ? $row['delivery_event_id'] : null;

            if (self::testFailureArmed('before_finalize_update')) {
                // Thrown INSIDE the open Database::transaction() closure,
                // so this triggers a real ROLLBACK (releasing the parent-
                // row lock acquired above too) — the property under test
                // is that the row is left exactly STAGED, never a
                // half-attached state, and a retried finalize() call
                // recovers cleanly.
                throw new \RuntimeException('TEST INJECTED FAILURE: before_finalize_update.');
            }

            Database::update('pod_evidence', [
                'status' => 'ATTACHED',
                'attached_at' => Clock::utc(),
                'active_signature_event_id' => $activeSignatureEventId,
            ], 'id = :id', ['id' => $row['id']]);

            // Re-selected, not trusted from the in-memory Clock::utc()
            // string above — MySQL's own DATETIME(3) formatting (a
            // trailing ".000") is what every OTHER read of this row will
            // ever see again, so this path must match it exactly rather
            // than returning a differently-formatted value just this once.
            return Database::selectOne('SELECT * FROM pod_evidence WHERE id = :id', ['id' => $row['id']]);
        });
    }

    // =======================================================================
    // Recovery resolver — DELIVERED only. See top-of-file note for why
    // FAILED/SKIPPED have no safe equivalent.
    // =======================================================================

    public static function resolveDeliveredEventId(string $planId, string $orderId): string
    {
        $driver = self::assertActiveDriver();
        $tenantId = Auth::tenantId();

        self::assertOwnedEligiblePlan($planId, $driver['id'], $tenantId);
        self::assertOrderMembership($planId, $orderId);

        $rows = Database::select(
            "SELECT id FROM delivery_events
              WHERE tenant_id = :t AND order_id = :o AND event_type = 'DELIVERED' AND recorded_by_driver_id = :d",
            ['t' => $tenantId, 'o' => $orderId, 'd' => $driver['id']]
        );

        if ($rows === []) {
            throw HttpException::notFound('Delivered event');
        }

        if (count($rows) > 1) {
            // Should be structurally impossible — every write path in
            // DriverPortalService::deliverOrder() short-circuits before a
            // second DELIVERED row could ever be inserted for the same
            // order. If this ever fires, that invariant has been broken
            // somewhere, and guessing which row is "the" one would be
            // exactly the ambiguity this phase was told to avoid — fail
            // loudly instead.
            error_log("PodEvidenceService: multiple DELIVERED delivery_events rows found for order $orderId — invariant violated.");
            throw new \RuntimeException('Could not uniquely resolve the delivered event for this order.');
        }

        return (string) $rows[0]['id'];
    }

    // =======================================================================
    // Authenticated viewing.
    // =======================================================================

    /** @return array{mimeType:string,absolutePath:string,byteSize:int} */
    public static function authorizeAndLoadForView(string $evidenceId): array
    {
        $role = Auth::role();

        if ($role === 'SUPER_ADMIN') {
            $row = Database::selectOne(
                "SELECT * FROM pod_evidence WHERE id = :id AND tenant_id = :t AND status = 'ATTACHED' AND deleted_at IS NULL",
                ['id' => $evidenceId, 't' => Auth::tenantId()]
            );
        } elseif ($role === 'DRIVER') {
            self::assertActiveDriver();
            $row = Database::selectOne(
                "SELECT * FROM pod_evidence
                  WHERE id = :id AND tenant_id = :t AND uploaded_by_user_id = :u AND status = 'ATTACHED' AND deleted_at IS NULL",
                ['id' => $evidenceId, 't' => Auth::tenantId(), 'u' => Auth::id()]
            );
        } else {
            throw HttpException::forbidden('Your role does not permit that.');
        }

        if ($row === null) {
            throw HttpException::notFound('Evidence');
        }

        $absolutePath = self::absolutePath($row['storage_key']);
        self::assertPathContainment($absolutePath);

        if (!is_file($absolutePath)) {
            // Deliberately NOT a 404 disguised as "never existed" — the DB
            // row is real and authorized; the file itself is the missing
            // part, which is an operational fault worth being distinct
            // from "no such evidence" in logs, even though the HTTP status
            // returned to the client is the same either way.
            error_log("PodEvidenceService: pod_evidence row {$row['id']} has no file at its storage_key.");
            throw HttpException::notFound('Evidence file');
        }

        // Access logging — see this class's own doc comment on the one
        // pre-existing limitation this inherits from Audit::record() itself.
        Audit::record('pod_evidence_viewed', 'pod_evidence', $row['id'],
            sprintf('%s viewed %s evidence', $role, strtolower($row['evidence_type'])));

        return [
            'mimeType' => $row['mime_type'],
            'absolutePath' => $absolutePath,
            'byteSize' => (int) $row['byte_size'],
        ];
    }

    // =======================================================================
    // Read-only orphan report — Vehicle Planning Phase 6E1. NO deletion
    // anywhere in this class; this is a dry-run reconciliation utility only,
    // for a human operator (or a future, separately-approved cleanup job)
    // to act on. Not wired to any HTTP route in this phase.
    // =======================================================================

    /** @return list<array<string,mixed>> */
    public static function orphanReport(int $olderThanHours = 48): array
    {
        $rows = Database::select(
            "SELECT id, tenant_id, order_id, evidence_type, status, storage_key, byte_size, created_at
               FROM pod_evidence
              WHERE status IN ('PENDING_UPLOAD', 'STAGED') AND deleted_at IS NULL
                AND created_at < DATE_SUB(NOW(), INTERVAL :h HOUR)
              ORDER BY created_at ASC",
            ['h' => $olderThanHours]
        );

        return array_map(static function (array $row): array {
            $path = self::absolutePath($row['storage_key']);

            return [
                'id' => $row['id'],
                'tenantId' => $row['tenant_id'],
                'orderId' => $row['order_id'],
                'evidenceType' => $row['evidence_type'],
                'status' => $row['status'],
                'byteSize' => (int) $row['byte_size'],
                'createdAt' => $row['created_at'],
                'fileExistsOnDisk' => is_file($path),
            ];
        }, $rows);
    }

    // =======================================================================
    // Admin review — Vehicle Planning Phase 6E3. Read-only throughout: never
    // calls stage()/finalize()/attach() or any business-write method above,
    // never writes to delivery_events/orders/vehicle_plans/pod_evidence.
    // =======================================================================

    /**
     * Complete/Partial/Missing/Not Applicable for every order in one plan —
     * Section 1 of this phase's own brief.
     *
     * Deliberately evidence-count-based ONLY (ATTACHED, non-deleted
     * pod_evidence rows keyed by evidence_type) — this phase's own audit
     * explicitly considered and rejected inferring "an approved evidence
     * exception was recorded" from delivery_events.notes: that column is a
     * single VARCHAR(500) the Driver's own free-text notes and the
     * "[POD] Photo not captured: <reason>" / "[POD] Signature not
     * captured: <reason>" exception lines (DriverPlanDetailPage.tsx's
     * handleConfirmDelivery) are joined into and then silently truncated to
     * 500 characters together — not a stable, parseable contract, and long
     * driver notes can push an exception marker line past that cutoff
     * entirely. Parsing it to decide PARTIAL vs COMPLETE would be exactly
     * the fragile parser this phase's own brief says to stop and report
     * instead of building. The practical effect: an order where the Driver
     * legitimately claimed a photo/signature exception shows the same
     * PARTIAL/MISSING status as a genuine evidence gap here — the raw notes
     * text is surfaced (never interpreted) via adminEvidenceForOrder()
     * below instead, for a human Admin to read and judge themselves.
     *
     * No Auth/role check here deliberately — this is a pure data fetch, not
     * an HTTP-reachable entry point. Its one caller,
     * VehiclePlanService::detail(), is already gated by
     * VehiclePlanController::show()'s own Auth::requireRole('SUPER_ADMIN'),
     * and this method exists only so detail() never re-fetches the order
     * set it already has just to compute a status alongside it.
     *
     * @param list<string> $orderIds
     * @return array<string,array<string,true>> orderId => set of ATTACHED, non-deleted evidence_type present
     */
    public static function attachedEvidenceTypesByOrder(array $orderIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $params = $orderIds;
        $params[] = $tenantId;

        $rows = Database::select(
            "SELECT order_id, evidence_type FROM pod_evidence
              WHERE order_id IN ($placeholders) AND tenant_id = ? AND status = 'ATTACHED' AND deleted_at IS NULL",
            $params
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']][$row['evidence_type']] = true;
        }

        return $out;
    }

    /**
     * No Auth/role check here either, for the identical reason
     * attachedEvidenceTypesByOrder() has none — see that method's own doc
     * comment.
     *
     * @param list<string> $orderIds
     * @return array<string,array{photoExceptionFlag:bool,photoExceptionReason:?string,signatureExceptionFlag:bool,signatureExceptionReason:?string}>
     *         orderId => the order's DELIVERED delivery_events row's
     *         structured exception fields (Vehicle Planning Phase 6E3A). An
     *         order with no DELIVERED row, or a legacy DELIVERED row from
     *         before this phase's migration, simply has no entry — treated
     *         as "neither exception declared" by derivePodStatus() below,
     *         never as an error.
     */
    public static function deliveredExceptionFlagsByOrder(array $orderIds, string $tenantId): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $params = $orderIds;
        $params[] = $tenantId;

        // At most one DELIVERED row per order — the same invariant
        // resolveDeliveredEventId() above already asserts (never merely
        // assumes) for its own, narrower purpose.
        $rows = Database::select(
            "SELECT order_id, photo_exception_flag, photo_exception_reason, signature_exception_flag, signature_exception_reason
               FROM delivery_events
              WHERE order_id IN ($placeholders) AND tenant_id = ? AND event_type = 'DELIVERED'",
            $params
        );

        $out = [];
        foreach ($rows as $row) {
            $out[$row['order_id']] = [
                'photoExceptionFlag' => (bool) $row['photo_exception_flag'],
                'photoExceptionReason' => $row['photo_exception_reason'],
                'signatureExceptionFlag' => (bool) $row['signature_exception_flag'],
                'signatureExceptionReason' => $row['signature_exception_reason'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string,true> $presentTypes evidence_type => true, ATTACHED+non-deleted only
     * @param array{photoExceptionFlag?:bool,photoExceptionReason?:?string,signatureExceptionFlag?:bool,signatureExceptionReason?:?string} $exceptions
     *        the order's DELIVERED row's structured exception fields (see
     *        deliveredExceptionFlagsByOrder() above) — an empty array
     *        (no DELIVERED row yet, or a legacy pre-6E3A row) is treated
     *        exactly like "neither exception declared", never an error.
     */
    public static function derivePodStatus(string $orderStatus, array $presentTypes, array $exceptions = []): string
    {
        if ($orderStatus !== 'DELIVERED') {
            return 'NOT_APPLICABLE';
        }

        // Vehicle Planning Phase 6E3A — a requirement is satisfied by
        // attached evidence OR a genuinely declared structured exception
        // (flag true AND a non-empty reason — never a bare flag with no
        // reason, which assertExceptionPayloadValid()/the DB CHECK
        // constraints already make structurally impossible for any row
        // written through the real Delivered write path, but this method
        // re-verifies rather than trusting that from data alone). Legacy
        // rows (both exception columns NULL) and rows with no DELIVERED
        // entry in $exceptions at all fall through to "not satisfied" here
        // exactly like a genuine gap — see this method's own top-of-class
        // note on why an exception is never inferred from free-text notes.
        $photoSatisfied = isset($presentTypes['DELIVERY_PHOTO'])
            || (($exceptions['photoExceptionFlag'] ?? false) && trim((string) ($exceptions['photoExceptionReason'] ?? '')) !== '');
        $signatureSatisfied = isset($presentTypes['SIGNATURE'])
            || (($exceptions['signatureExceptionFlag'] ?? false) && trim((string) ($exceptions['signatureExceptionReason'] ?? '')) !== '');

        if ($photoSatisfied && $signatureSatisfied) {
            return 'COMPLETE';
        }

        if ($photoSatisfied || $signatureSatisfied) {
            return 'PARTIAL';
        }

        return 'MISSING';
    }

    /**
     * Full POD context + safe evidence metadata for one order — Sections 2
     * and 4. Never returns storage_key/sha256/upload_token/
     * request_fingerprint/uploaded_by_user_id/filesystem path — the same
     * field-omission discipline present() already establishes for the
     * Driver-facing DTO.
     *
     * Works for a plan in ANY status, including COMPLETED (Section 6:
     * "Completed plans must still allow Admin to review existing POD
     * evidence") — this deliberately does NOT reuse
     * assertOwnedEligiblePlan(), which is a DRIVER-ownership check scoped to
     * DISPATCHED/COMPLETED only and has no meaning for an Admin reading
     * history. An Admin reviewing evidence has no "owned by" relationship to
     * the plan at all, only tenant membership.
     *
     * @return array<string,mixed>
     */
    public static function adminEvidenceForOrder(string $planId, string $orderId): array
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();

        $plan = Database::selectOne(
            'SELECT id FROM vehicle_plans WHERE id = :id AND tenant_id = :t',
            ['id' => $planId, 't' => $tenantId]
        );
        if ($plan === null) {
            throw HttpException::notFound('Vehicle plan');
        }

        $order = Database::selectOne(
            'SELECT o.id, o.order_number, o.status AS order_status,
                    r.id AS retailer_id, r.shop_name, r.code AS retailer_code
               FROM vehicle_plan_orders vpo
               JOIN orders o ON o.id = vpo.order_id
               JOIN retailers r ON r.id = o.retailer_id
              WHERE vpo.vehicle_plan_id = :p AND vpo.order_id = :o AND vpo.removed_at IS NULL',
            ['p' => $planId, 'o' => $orderId]
        );
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        // Every delivery_events row for this order — DELIVERED and every
        // FAILED/SKIPPED attempt alike (ARRIVED never has an order_id, so
        // it can never match here). Mirrors
        // VehiclePlanService::fetchEventPage()'s own driver-name join
        // exactly, scoped by order instead of paginated by plan, so this
        // never depends on where in that separate history page this
        // order's own event happens to fall.
        $eventRows = Database::select(
            'SELECT de.id, de.event_type, de.created_at, de.recipient_name, de.notes, de.failure_reason,
                    de.photo_exception_flag, de.photo_exception_reason,
                    de.signature_exception_flag, de.signature_exception_reason,
                    d.name AS driver_name, d.code AS driver_code
               FROM delivery_events de
               LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
              WHERE de.tenant_id = :t AND de.vehicle_plan_id = :p AND de.order_id = :o
              ORDER BY de.created_at ASC, de.order_event_seq ASC, de.id ASC',
            ['t' => $tenantId, 'p' => $planId, 'o' => $orderId]
        );

        $evidenceRows = Database::select(
            "SELECT id, evidence_type, delivery_event_id, status, created_at, attached_at
               FROM pod_evidence
              WHERE tenant_id = :t AND order_id = :o AND status = 'ATTACHED' AND deleted_at IS NULL
              ORDER BY created_at ASC",
            ['t' => $tenantId, 'o' => $orderId]
        );

        return self::buildOrderPodResponse($order, $eventRows, $evidenceRows);
    }

    /**
     * Vehicle Planning Phase 6E3B — Admin POD review reachable from the
     * Orders list / Order Detail, for a Delivered order that may or may not
     * still have an active vehicle_plan_orders membership (an order can be
     * removed from a plan, or reassigned, long after it was delivered).
     *
     * Deliberately takes ONLY orderId — no planId input, and no assumption
     * that one is needed. The historical plan association (when the Admin
     * viewer wants to show which plan an order was delivered under) is read
     * straight from delivery_events.vehicle_plan_id, which is set once at
     * delivery time and never touched again — the literal record of what
     * happened, not a guess, and unaffected by any LATER membership change.
     * An order with zero delivery_events rows at all (never went through
     * the Vehicle Planning delivery flow, or predates it) simply has no
     * such history — derivePodStatus() correctly reports MISSING for a
     * DELIVERED order in that state, the same honest answer as any other
     * order with no evidence and no declared exception, never an error and
     * never a guessed association.
     *
     * @return array<string,mixed>
     */
    public static function adminEvidenceForOrderOnly(string $orderId): array
    {
        Auth::requireRole('SUPER_ADMIN');
        $tenantId = Auth::tenantId();

        $order = Database::selectOne(
            'SELECT o.id, o.order_number, o.status AS order_status,
                    r.id AS retailer_id, r.shop_name, r.code AS retailer_code
               FROM orders o
               JOIN retailers r ON r.id = o.retailer_id
              WHERE o.id = :o AND o.tenant_id = :t AND o.deleted_at IS NULL',
            ['o' => $orderId, 't' => $tenantId]
        );
        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        $eventRows = Database::select(
            'SELECT de.id, de.event_type, de.created_at, de.recipient_name, de.notes, de.failure_reason,
                    de.photo_exception_flag, de.photo_exception_reason,
                    de.signature_exception_flag, de.signature_exception_reason,
                    de.vehicle_plan_id, vp.plan_number,
                    d.name AS driver_name, d.code AS driver_code
               FROM delivery_events de
               LEFT JOIN drivers d ON d.id = de.recorded_by_driver_id
               LEFT JOIN vehicle_plans vp ON vp.id = de.vehicle_plan_id
              WHERE de.tenant_id = :t AND de.order_id = :o
              ORDER BY de.created_at ASC, de.order_event_seq ASC, de.id ASC',
            ['t' => $tenantId, 'o' => $orderId]
        );

        $evidenceRows = Database::select(
            "SELECT id, evidence_type, delivery_event_id, status, created_at, attached_at
               FROM pod_evidence
              WHERE tenant_id = :t AND order_id = :o AND status = 'ATTACHED' AND deleted_at IS NULL
              ORDER BY created_at ASC",
            ['t' => $tenantId, 'o' => $orderId]
        );

        $response = self::buildOrderPodResponse($order, $eventRows, $evidenceRows);
        // The one field adminEvidenceForOrder() (plan-scoped, planId already
        // known to that caller) never needed: which plan each event actually
        // happened under, resolved from the event's own historical record.
        foreach ($response['events'] as $i => $event) {
            $response['events'][$i]['planNumber'] = $eventRows[$i]['plan_number'] ?? null;
        }

        return $response;
    }

    /**
     * Shared response shape for both adminEvidenceForOrder() (plan-scoped)
     * and adminEvidenceForOrderOnly() (order-scoped) — everything after
     * order/event/evidence rows have already been fetched and authorized by
     * the caller. Never returns storage_key/sha256/upload_token/
     * request_fingerprint/uploaded_by_user_id/filesystem path.
     *
     * @param array<string,mixed> $order
     * @param list<array<string,mixed>> $eventRows
     * @param list<array<string,mixed>> $evidenceRows
     * @return array<string,mixed>
     */
    private static function buildOrderPodResponse(array $order, array $eventRows, array $evidenceRows): array
    {
        $presentTypes = [];
        foreach ($evidenceRows as $row) {
            $presentTypes[$row['evidence_type']] = true;
        }

        // The DELIVERED row's own structured exception fields, if one
        // exists — at most one DELIVERED row per order (same invariant
        // resolveDeliveredEventId() asserts). A FAILED/SKIPPED-only order
        // (or one with no delivery activity at all) simply has none, which
        // derivePodStatus() already treats as NOT_APPLICABLE anyway via
        // $order['order_status'].
        $deliveredRow = null;
        foreach ($eventRows as $r) {
            if ($r['event_type'] === 'DELIVERED') {
                $deliveredRow = $r;
                break;
            }
        }
        $exceptions = $deliveredRow === null ? [] : [
            'photoExceptionFlag' => (bool) $deliveredRow['photo_exception_flag'],
            'photoExceptionReason' => $deliveredRow['photo_exception_reason'],
            'signatureExceptionFlag' => (bool) $deliveredRow['signature_exception_flag'],
            'signatureExceptionReason' => $deliveredRow['signature_exception_reason'],
        ];

        return [
            'orderId' => $order['id'],
            'orderNumber' => $order['order_number'],
            'orderStatus' => $order['order_status'],
            'retailer' => ['id' => $order['retailer_id'], 'name' => $order['shop_name'], 'code' => $order['retailer_code']],
            'podStatus' => self::derivePodStatus((string) $order['order_status'], $presentTypes, $exceptions),
            'events' => array_map(static fn (array $r): array => [
                'eventId' => $r['id'],
                'eventType' => $r['event_type'],
                'occurredAt' => $r['created_at'],
                'driverName' => $r['driver_name'],
                'driverCode' => $r['driver_code'],
                'recipientName' => $r['recipient_name'],
                'notes' => $r['notes'],
                'failureReason' => $r['failure_reason'],
                // Vehicle Planning Phase 6E3A — structured, never inferred
                // from `notes`. NULL on every legacy (pre-migration) row and
                // every FAILED/SKIPPED row (these columns only ever get a
                // real value from the DELIVERED write path).
                'photoExceptionFlag' => $r['photo_exception_flag'] === null ? null : (bool) $r['photo_exception_flag'],
                'photoExceptionReason' => $r['photo_exception_reason'],
                'signatureExceptionFlag' => $r['signature_exception_flag'] === null ? null : (bool) $r['signature_exception_flag'],
                'signatureExceptionReason' => $r['signature_exception_reason'],
            ], $eventRows),
            'evidence' => array_map(static fn (array $r): array => [
                'evidenceId' => $r['id'],
                'evidenceType' => $r['evidence_type'],
                'eventId' => $r['delivery_event_id'],
                'status' => $r['status'],
                'createdAt' => $r['created_at'],
                'attachedAt' => $r['attached_at'],
                'viewUrl' => '/evidence/' . $r['id'] . '/view',
            ], $evidenceRows),
        ];
    }

    // =======================================================================
    // Shared authorization helpers — independent, read-only re-derivations;
    // see this class's own top-of-file note on why these are not shared
    // with DriverPortalService's private methods.
    // =======================================================================

    private static function assertActiveDriver(): array
    {
        $driverId = Auth::driverId();
        if ($driverId === null) {
            throw HttpException::forbidden('No driver profile is linked to this account.');
        }

        $driver = Database::selectOne(
            'SELECT * FROM drivers WHERE id = :id AND tenant_id = :t AND deleted_at IS NULL',
            ['id' => $driverId, 't' => Auth::tenantId()]
        );

        if ($driver === null || (int) $driver['is_active'] !== 1) {
            throw HttpException::forbidden('Your driver profile is not active. Please contact your administrator.');
        }

        return $driver;
    }

    /**
     * Read-only equivalent of DriverPortalService::lockOwnedDispatchedPlan()
     * — no FOR UPDATE lock (POD evidence never writes to vehicle_plans),
     * and DISPATCHED or COMPLETED are both eligible (never just DISPATCHED)
     * so that recovery evidence can still be attached after Admin has
     * closed the trip — never reopening the plan, never touching its
     * status, exactly as this phase's own brief requires.
     */
    private static function assertOwnedEligiblePlan(string $planId, string $driverId, string $tenantId): array
    {
        $plan = Database::selectOne(
            'SELECT * FROM vehicle_plans WHERE id = :id AND tenant_id = :t',
            ['id' => $planId, 't' => $tenantId]
        );

        if ($plan === null || $plan['deleted_at'] !== null || $plan['driver_id'] !== $driverId) {
            throw HttpException::notFound('Vehicle plan');
        }

        if (!in_array($plan['status'], ['DISPATCHED', 'COMPLETED'], true)) {
            throw HttpException::conflict(
                'This plan is ' . strtolower($plan['status']) . ' — delivery evidence is only available once a plan has been dispatched.'
            );
        }

        return $plan;
    }

    private static function assertOrderMembership(string $planId, string $orderId): void
    {
        $membership = Database::selectOne(
            'SELECT 1 FROM vehicle_plan_orders WHERE vehicle_plan_id = :p AND order_id = :o AND removed_at IS NULL',
            ['p' => $planId, 'o' => $orderId]
        );

        if ($membership === null) {
            throw HttpException::notFound('Order');
        }
    }

    /**
     * The core exact-association check. Every field named in this phase's
     * own authorization requirements is verified against the SAME row in
     * ONE query — tenant, plan, order, and recording driver must all match
     * simultaneously, and the event's own type must be compatible with the
     * evidence being staged. ARRIVED is refused explicitly, never merely
     * by omission (it has no order_id to match against in the first place,
     * so it would already fail the order_id check — this makes the refusal
     * an intentional, named rule rather than an accidental side effect).
     */
    private static function assertEventAssociation(
        string $deliveryEventId, string $planId, string $orderId, string $driverId, string $tenantId, string $evidenceType,
    ): array {
        $event = Database::selectOne(
            'SELECT * FROM delivery_events
              WHERE id = :id AND tenant_id = :t AND vehicle_plan_id = :p AND order_id = :o AND recorded_by_driver_id = :d',
            ['id' => $deliveryEventId, 't' => $tenantId, 'p' => $planId, 'o' => $orderId, 'd' => $driverId]
        );

        if ($event === null) {
            throw HttpException::notFound('Delivery event');
        }

        if ($event['event_type'] === 'ARRIVED') {
            throw HttpException::businessRule('deliveryEventId', 'Evidence cannot be attached to an arrival event.');
        }

        $compatible = self::COMPATIBLE_EVENT_TYPES[$evidenceType] ?? [];
        if (!in_array($event['event_type'], $compatible, true)) {
            throw HttpException::businessRule(
                'evidenceType',
                strtolower(str_replace('_', ' ', $evidenceType)) . ' evidence cannot be attached to a ' . strtolower($event['event_type']) . ' event.'
            );
        }

        return $event;
    }

    private static function assertUnderCap(string $deliveryEventId, string $evidenceType): void
    {
        if ($evidenceType === 'SIGNATURE') {
            // The real guarantee is the UNIQUE constraint at attach time —
            // this is only a friendlier, earlier error for the common case.
            return;
        }

        $cap = $evidenceType === 'DELIVERY_PHOTO' ? self::MAX_DELIVERY_PHOTOS : self::MAX_EXCEPTION_PHOTOS;
        $count = (int) Database::scalar(
            "SELECT COUNT(*) FROM pod_evidence
              WHERE delivery_event_id = :e AND evidence_type = :t AND status IN ('STAGED', 'ATTACHED') AND deleted_at IS NULL",
            ['e' => $deliveryEventId, 't' => $evidenceType]
        );

        if ($count >= $cap) {
            throw HttpException::conflict(
                $evidenceType === 'DELIVERY_PHOTO'
                    ? 'This delivery already has the maximum number of photos.'
                    : 'This attempt already has a photo attached.'
            );
        }
    }

    private static function assertValidEvidenceType(string $evidenceType): void
    {
        if (!array_key_exists($evidenceType, self::COMPATIBLE_EVENT_TYPES)) {
            throw HttpException::validation(['evidenceType' => ['Choose a valid evidence type.']]);
        }
    }

    private static function findOwnEvidence(string $evidenceId, string $tenantId, string $userId): array
    {
        $row = Database::selectOne(
            'SELECT * FROM pod_evidence WHERE id = :id AND tenant_id = :t AND uploaded_by_user_id = :u AND deleted_at IS NULL',
            ['id' => $evidenceId, 't' => $tenantId, 'u' => $userId]
        );

        if ($row === null) {
            throw HttpException::notFound('Evidence');
        }

        return $row;
    }

    /**
     * Vehicle Planning Phase 7E3D — replaces the old order_id-only
     * planIdForOrder() (removed_at IS NULL, no ORDER BY, no tenant filter),
     * which became genuinely ambiguous once a released historical
     * membership (Plan A) and a new active membership (Plan B) can coexist
     * for the same order: MySQL's own unordered LIMIT 1 could non-
     * deterministically pick either plan, occasionally 404-ing a
     * legitimate finalize() call. delivery_events.vehicle_plan_id is the
     * exact, authoritative, never-touched-again record of which plan THIS
     * SPECIFIC delivery attempt happened under — the same "the literal
     * record of what happened, not a guess" association
     * adminEvidenceForOrderOnly() already reads directly for its own,
     * unrelated purpose. Every pod_evidence row is staged against an exact
     * $deliveryEventId (stage()'s own required parameter), so this is never
     * an inference — it is the fixed fact recorded at staging time.
     */
    private static function planIdForDeliveryEvent(string $deliveryEventId, string $tenantId): string
    {
        $planId = Database::scalar(
            'SELECT vehicle_plan_id FROM delivery_events WHERE id = :id AND tenant_id = :t',
            ['id' => $deliveryEventId, 't' => $tenantId]
        );

        if ($planId === null) {
            throw HttpException::notFound('Delivery event');
        }

        return (string) $planId;
    }

    private static function findByUploadToken(string $tenantId, string $uploadToken): ?array
    {
        return Database::selectOne(
            'SELECT * FROM pod_evidence WHERE tenant_id = :t AND upload_token = :k',
            ['t' => $tenantId, 'k' => $uploadToken]
        );
    }

    private static function buildFingerprint(array $payload): string
    {
        ksort($payload);

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** Never business data returned to a client — see present()'s own field list. */
    private static function present(array $row): array
    {
        return [
            'evidenceId' => $row['id'],
            'evidenceType' => $row['evidence_type'],
            'status' => $row['status'],
            'byteSize' => (int) $row['byte_size'],
            'mimeType' => $row['mime_type'],
            'orderId' => $row['order_id'],
            'deliveryEventId' => $row['delivery_event_id'],
            'createdAt' => $row['created_at'],
            'attachedAt' => $row['attached_at'] ?? null,
        ];
    }

    // =======================================================================
    // Private storage — outside public_html entirely. Never a client-
    // supplied path at any point; every path this class ever touches is
    // built from a server-generated UUID and a fixed root.
    // =======================================================================

    private static function storageRoot(): string
    {
        // Mirrors UploadController::uploadRoot()'s own doc comment on why
        // this cannot be hardcoded — but lands OUTSIDE whatever this
        // deployment calls its web root, deliberately never inside
        // public_html/public. dirname(__DIR__, 2) from src/Domain/ is the
        // api-php application root (a sibling of public_html, not a parent
        // of it — confirmed against this exact production layout).
        return dirname(__DIR__, 2) . '/storage/pod_evidence';
    }

    private static function newStorageKey(string $tenantId, string $ext): string
    {
        // Tenant-namespaced, date-sharded, UUID-named — never derived from
        // order number, retailer name, or any other business identifier
        // that could leak information through the path itself, and never
        // from a client-supplied filename.
        return $tenantId . '/' . date('Y/m') . '/' . Uuid::v4() . '.' . $ext;
    }

    private static function absolutePath(string $storageKey): string
    {
        return self::storageRoot() . '/' . $storageKey;
    }

    /**
     * Path-traversal containment check. storage_key is always server-
     * generated (never client input) so this is defense-in-depth rather
     * than the primary control — but it is verified for real, not merely
     * assumed, on every view.
     */
    private static function assertPathContainment(string $absolutePath): void
    {
        $root = realpath(self::storageRoot());
        $resolvedDir = realpath(dirname($absolutePath));

        if ($root === false || $resolvedDir === false || !str_starts_with($resolvedDir . '/', $root . '/')) {
            throw HttpException::notFound('Evidence file');
        }
    }

    private static function isDuplicateKey(\PDOException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    /** Mirrors DriverPortalService::isTransientDeadlock() exactly — see that method's own doc comment. */
    private static function isTransientDeadlock(\PDOException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        return $e->getCode() === '40001' || $driverCode === 1213 || $driverCode === 1205;
    }
}
