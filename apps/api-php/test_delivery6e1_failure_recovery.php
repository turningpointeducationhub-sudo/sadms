<?php declare(strict_types=1);

/**
 * Vehicle Planning Phase 6E1 Safety Gate — filesystem failure recovery.
 *
 * Uses PodEvidenceService::TESTING_ONLY_failAt() (a single-shot, no-op-
 * unless-armed injection hook that exists solely for this file — see that
 * method's own doc comment) to force the exact "successful X, then Y
 * fails" scenarios the reserve-then-write design depends on being safe,
 * WITHOUT claiming reserve-then-write makes a DB-after-file failure
 * impossible — each scenario below is a real thrown exception from the
 * real code path, verified against real on-disk/in-DB state afterward,
 * never merely reasoned about.
 *
 * Run: php test_delivery6e1_failure_recovery.php
 */

require __DIR__ . '/test_delivery6e1_bootstrap.php';

use App\Core\Database;
use App\Domain\PodEvidenceService;
use App\Support\Uuid;

$pass = 0;
$fail = 0;

function check(string $label, callable $fn): void
{
    global $pass, $fail;

    try {
        $fn();
        echo "PASS: $label\n";
        $pass++;
    } catch (\Throwable $e) {
        echo 'FAIL: ' . $label . ' -- ' . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertSame(mixed $expected, mixed $actual, string $context = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException("$context: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function storagePathFor(string $evidenceId): string
{
    $key = Database::scalar('SELECT storage_key FROM pod_evidence WHERE id = :id', ['id' => $evidenceId]);

    return __DIR__ . '/storage/pod_evidence/' . $key;
}

function fixture(string $suffix): array
{
    d6e1SeedBase();
    $f = d6e1BuildDispatchedPlanWithOrder($suffix);
    \App\Core\Auth::set(['id' => $f['driverUserId'], 'tenant_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'role' => 'DRIVER', 'driver_id' => $f['driverId']]);
    $f['eventId'] = d6e1DeliverAndGetEventId($f['planId'], $f['orderId']);

    return $f;
}

// =========================================================================
// 1. Failure at the temporary write
// =========================================================================

check('F1. a failure at the temporary write leaves no file and the row at PENDING_UPLOAD; a retry with the same token/content recovers cleanly', function (): void {
    $f = fixture('f1');
    $token = Uuid::v4();
    $bytes = d6e1Jpeg();

    PodEvidenceService::TESTING_ONLY_failAt('after_temp_write');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
        throw new \RuntimeException('expected the injected failure to throw');
    } catch (\RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'Could not write'), 'genuine write-failure message: ' . $e->getMessage());
    }

    $row = Database::selectOne('SELECT * FROM pod_evidence WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame('PENDING_UPLOAD', $row['status'], 'row committed but still PENDING_UPLOAD');
    $path = __DIR__ . '/storage/pod_evidence/' . $row['storage_key'];
    assertTrue(!is_file($path), 'no file left at the final path');
    $tmpFiles = glob($path . '.tmp-*');
    assertTrue($tmpFiles === [] || $tmpFiles === false, 'no orphaned .tmp- file left behind either');

    $recovered = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
    assertSame('STAGED', $recovered['status'], 'retry with the same token/content recovers to STAGED');
    assertTrue(is_file($path) && hash_file('sha256', $path) === hash('sha256', $bytes), 'the file now genuinely holds the expected bytes');
});

// =========================================================================
// 2. Failure immediately after a successful rename
// =========================================================================

check('F2. a crash immediately after a successful rename leaves the file genuinely on disk but the row at PENDING_UPLOAD; retry detects it via the idempotent fast path and never rewrites it', function (): void {
    $f = fixture('f2');
    $token = Uuid::v4();
    $bytes = d6e1Jpeg();

    PodEvidenceService::TESTING_ONLY_failAt('after_rename');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
        throw new \RuntimeException('expected the injected failure to throw');
    } catch (\RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'after_rename'), 'the injected exception: ' . $e->getMessage());
    }

    $row = Database::selectOne('SELECT * FROM pod_evidence WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame('PENDING_UPLOAD', $row['status'], 'row still PENDING_UPLOAD even though the file already exists');
    $path = __DIR__ . '/storage/pod_evidence/' . $row['storage_key'];
    assertTrue(is_file($path), 'the file genuinely exists — rename really did succeed before the injected crash');
    $mtimeBefore = filemtime($path);

    usleep(1_100_000);
    $recovered = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
    clearstatcache(true, $path);
    assertSame('STAGED', $recovered['status'], 'retry recovers to STAGED');
    assertSame($mtimeBefore, filemtime($path), 'the file was never rewritten — the idempotent fast path recognized it as already correct');
});

// =========================================================================
// 3. A corrupted on-disk file is detected and healed by retry
// =========================================================================

check('F3. a file corrupted after rename fails post-write verification; retry detects the mismatch and safely rewrites it correctly', function (): void {
    $f = fixture('f3');
    $token = Uuid::v4();
    $bytes = d6e1Jpeg();

    PodEvidenceService::TESTING_ONLY_failAt('corrupt_before_hash_verify');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
        throw new \RuntimeException('expected the injected failure to throw');
    } catch (\RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'verification'), 'genuine verification-failure message: ' . $e->getMessage());
    }

    $row = Database::selectOne('SELECT * FROM pod_evidence WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame('PENDING_UPLOAD', $row['status'], 'row still PENDING_UPLOAD — never marked STAGED against corrupt bytes');
    $path = __DIR__ . '/storage/pod_evidence/' . $row['storage_key'];
    assertTrue(hash_file('sha256', $path) !== hash('sha256', $bytes), 'the on-disk file is genuinely corrupted right now');

    $recovered = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
    assertSame('STAGED', $recovered['status'], 'retry heals the corruption');
    assertSame(hash('sha256', $bytes), hash_file('sha256', $path), 'the file now holds the correct bytes — the mismatch triggered a real rewrite, not a false skip');
});

// =========================================================================
// 4. Failure at the STAGED database update
// =========================================================================

check('F4. a failure at the STAGED update leaves a correct file on disk but the row at PENDING_UPLOAD; retry completes the update without rewriting the file', function (): void {
    $f = fixture('f4');
    $token = Uuid::v4();
    $bytes = d6e1Jpeg();

    PodEvidenceService::TESTING_ONLY_failAt('before_staged_update');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
        throw new \RuntimeException('expected the injected failure to throw');
    } catch (\RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'before_staged_update'), 'the injected exception: ' . $e->getMessage());
    }

    $row = Database::selectOne('SELECT * FROM pod_evidence WHERE order_id = :o', ['o' => $f['orderId']]);
    assertSame('PENDING_UPLOAD', $row['status'], 'row still PENDING_UPLOAD');
    $path = __DIR__ . '/storage/pod_evidence/' . $row['storage_key'];
    assertSame(hash('sha256', $bytes), hash_file('sha256', $path), 'the file is already correct on disk');
    $mtimeBefore = filemtime($path);

    usleep(1_100_000);
    $recovered = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', $token, $bytes);
    clearstatcache(true, $path);
    assertSame('STAGED', $recovered['status'], 'retry completes the state transition');
    assertSame($mtimeBefore, filemtime($path), 'the already-correct file was never rewritten');
});

// =========================================================================
// 5. Failure at the finalize (ATTACHED) database update
// =========================================================================

check('F5. a failure at the finalize update rolls back cleanly — the row stays STAGED, never a half-attached state; retry finalizes correctly', function (): void {
    $f = fixture('f5');
    $staged = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg());

    PodEvidenceService::TESTING_ONLY_failAt('before_finalize_update');
    try {
        PodEvidenceService::finalize($staged['evidenceId']);
        throw new \RuntimeException('expected the injected failure to throw');
    } catch (\RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'before_finalize_update'), 'the injected exception: ' . $e->getMessage());
    }

    $row = Database::selectOne('SELECT status, attached_at FROM pod_evidence WHERE id = :id', ['id' => $staged['evidenceId']]);
    assertSame('STAGED', $row['status'], 'never a half-attached state — status is exactly STAGED, not ATTACHED');
    assertSame(null, $row['attached_at'], 'attached_at was never set');

    $recovered = PodEvidenceService::finalize($staged['evidenceId']);
    assertSame('ATTACHED', $recovered['status'], 'retry finalizes correctly');
});

check('F5b. a rolled-back finalize failure never counts toward the photo cap — a genuine 3rd photo still succeeds afterward', function (): void {
    $f = fixture('f6');

    $s1 = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg(200, 150));
    PodEvidenceService::finalize($s1['evidenceId']);

    $s2 = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg(210, 150));
    PodEvidenceService::TESTING_ONLY_failAt('before_finalize_update');
    try {
        PodEvidenceService::finalize($s2['evidenceId']);
    } catch (\RuntimeException) {
        // expected — this attempt was rolled back, on purpose
    }

    // The rolled-back attempt above must not have consumed a cap slot —
    // re-finalizing it, THEN adding a genuine 3rd photo, must both succeed.
    PodEvidenceService::finalize($s2['evidenceId']);
    $s3 = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg(220, 150));
    $attached3 = PodEvidenceService::finalize($s3['evidenceId']);
    assertSame('ATTACHED', $attached3['status'], 'the real 3rd photo attaches successfully');

    $count = (int) Database::scalar(
        "SELECT COUNT(*) FROM pod_evidence WHERE delivery_event_id = :e AND status = 'ATTACHED'",
        ['e' => $f['eventId']]
    );
    assertSame(3, $count, 'exactly 3 attached, not 2 and not 4 — the rollback truly never counted');
});

// =========================================================================
// 6. No cross-upload interference
// =========================================================================

check('F6. a failed upload never disturbs a different, unrelated in-flight upload for the same event', function (): void {
    $f = fixture('f7');

    $good = PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg(200, 150));
    $goodPath = storagePathFor($good['evidenceId']);
    $goodHashBefore = hash_file('sha256', $goodPath);

    PodEvidenceService::TESTING_ONLY_failAt('after_temp_write');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg(210, 150));
    } catch (\RuntimeException) {
        // expected
    }

    assertTrue(is_file($goodPath), 'the unrelated, already-staged upload\'s file is untouched');
    assertSame($goodHashBefore, hash_file('sha256', $goodPath), 'and its content is byte-identical to before');
    $goodRow = Database::selectOne('SELECT status FROM pod_evidence WHERE id = :id', ['id' => $good['evidenceId']]);
    assertSame('STAGED', $goodRow['status'], 'and its own status is untouched');
});

// =========================================================================
// 7. Orphan documentation — a genuinely abandoned (never-retried) upload
// =========================================================================

check('F7. a genuinely abandoned upload (no retry ever attempted) is never silently lost — it surfaces in the documented orphan report', function (): void {
    $f = fixture('f8');

    PodEvidenceService::TESTING_ONLY_failAt('after_temp_write');
    try {
        PodEvidenceService::stage($f['planId'], $f['orderId'], $f['eventId'], 'DELIVERY_PHOTO', Uuid::v4(), d6e1Jpeg());
    } catch (\RuntimeException) {
        // expected — and this time, deliberately never retried
    }

    $abandoned = Database::selectOne('SELECT id FROM pod_evidence WHERE order_id = :o', ['o' => $f['orderId']]);
    Database::run('UPDATE pod_evidence SET created_at = DATE_SUB(NOW(), INTERVAL 72 HOUR) WHERE id = :id', ['id' => $abandoned['id']]);

    $report = PodEvidenceService::orphanReport(48);
    $ids = array_column($report, 'id');
    assertTrue(in_array($abandoned['id'], $ids, true), 'the abandoned PENDING_UPLOAD row is listed — a documented, visible recovery path, never silent loss');
});

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
