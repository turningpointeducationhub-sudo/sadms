<?php declare(strict_types=1);

/**
 * Shared bootstrap for the Payment / Collection Summary report test harness.
 *
 * Same approach as test_payment_bootstrap.php (no PHPUnit in this project):
 * points the REAL, unmodified Database.php/Auth.php/Config.php/Request.php/
 * Response.php/ListQuery.php/OrderFilter.php/OrderStatus.php at the same
 * throwaway local MySQL database Payment V1's own tests already use
 * (sadms_payment_test — already has orders/payments/retailers/
 * sales_executives/users/tenants in exactly the shape this report reads),
 * and calls PaymentReportController::summary() exactly as production would.
 *
 * A separate bootstrap file rather than extending test_payment_bootstrap.php
 * — this report needs OrderFilter.php and PaymentReportController.php that
 * file never required, and duplicating a bootstrap is lower-risk than
 * editing one every existing payment test already depends on.
 */

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3306');
putenv('DB_NAME=sadms_payment_test');
putenv('DB_USER=root');
putenv('DB_PASS=');
putenv('APP_ENV=testing');

require __DIR__ . '/src/Core/Config.php';
require __DIR__ . '/src/Core/HttpException.php';
require __DIR__ . '/src/Core/Database.php';
require __DIR__ . '/src/Core/Auth.php';
require __DIR__ . '/src/Core/Request.php';
require __DIR__ . '/src/Core/Response.php';
require __DIR__ . '/src/Core/ListQuery.php';
require __DIR__ . '/src/Support/Clock.php';
require __DIR__ . '/src/Support/Money.php';
require __DIR__ . '/src/Support/Uuid.php';
require __DIR__ . '/src/Domain/OrderStatus.php';
require __DIR__ . '/src/Domain/OrderFilter.php';
require __DIR__ . '/src/Http/Controllers/PaymentReportController.php';

use App\Core\Auth;
use App\Core\Database;

const TENANT_A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
const TENANT_B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

const ADMIN_ID = 'admin000-0000-0000-0000-000000000001';

const SE_1 = 'se111111-1111-1111-1111-111111111111';
const SE_2 = 'se222222-2222-2222-2222-222222222222';
const USER_SE1 = 'use11111-1111-1111-1111-111111111111';
const USER_SE2 = 'use22222-2222-2222-2222-222222222222';

const RETAILER_1 = 'r1111111-1111-1111-1111-111111111111';
const RETAILER_2 = 'r2222222-2222-2222-2222-222222222222';

function setAdmin(): void
{
    Auth::set(['id' => ADMIN_ID, 'tenant_id' => TENANT_A, 'role' => 'SUPER_ADMIN']);
}

function setExecutive(string $salesExecutiveId): void
{
    $userId = $salesExecutiveId === SE_1 ? USER_SE1 : USER_SE2;
    Auth::set([
        'id' => $userId, 'tenant_id' => TENANT_A, 'role' => 'SALES_EXECUTIVE',
        'sales_executive_id' => $salesExecutiveId,
    ]);
}

function seedBase(): void
{
    // Vehicle Planning Phase 7G2 — credit_note_items/credit_notes/invoices
    // deleted first: credit_note_items has a plain FK into credit_notes,
    // and credit_notes has a plain FK into invoices, so deleting either
    // parent first would fail with a real integrity-constraint violation
    // the moment an earlier scenario in this file (or a sibling suite
    // sharing this database) has left rows behind — the same RESTRICT-FK
    // ordering reasoning d6aSeedBase() documents for itself in
    // test_delivery6a_bootstrap.php.
    // Refund register (2026-09-25): refunds reference orders/users, and supersedes_refund_id is self-referencing,
    // so break self-references then clear them first. Guarded — not every database this bootstrap can point at has
    // the migration (same pattern as test_delivery6a_bootstrap.php).
    if ((int) Database::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'refunds'") > 0) {
        Database::run('UPDATE refunds SET supersedes_refund_id = NULL');
        Database::run('DELETE FROM refunds');
    }
    foreach (['credit_note_items', 'credit_notes', 'document_seller_snapshots', 'invoices', 'payments', 'orders', 'sales_executives', 'retailers', 'users', 'tenants', 'audit_logs'] as $table) {
        Database::run("DELETE FROM `$table`");
    }

    Database::insert('tenants', ['id' => TENANT_A, 'name' => 'Tenant A']);
    Database::insert('tenants', ['id' => TENANT_B, 'name' => 'Tenant B']);

    Database::insert('users', ['id' => USER_SE1, 'tenant_id' => TENANT_A, 'name' => 'Asha Patil', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => USER_SE2, 'tenant_id' => TENANT_A, 'name' => 'Ravi Shah', 'role' => 'SALES_EXECUTIVE']);
    Database::insert('users', ['id' => ADMIN_ID, 'tenant_id' => TENANT_A, 'name' => 'Admin', 'role' => 'SUPER_ADMIN']);

    Database::insert('sales_executives', ['id' => SE_1, 'tenant_id' => TENANT_A, 'user_id' => USER_SE1, 'employee_code' => 'EMP001']);
    Database::insert('sales_executives', ['id' => SE_2, 'tenant_id' => TENANT_A, 'user_id' => USER_SE2, 'employee_code' => 'EMP002']);

    Database::insert('retailers', ['id' => RETAILER_1, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop One', 'code' => 'SHOP1']);
    Database::insert('retailers', ['id' => RETAILER_2, 'tenant_id' => TENANT_A, 'shop_name' => 'Shop Two', 'code' => 'SHOP2']);
}

/** @param array<string,mixed> $overrides */
function seedOrder(string $id, array $overrides = []): void
{
    Database::insert('orders', array_merge([
        'id' => $id,
        'tenant_id' => TENANT_A,
        'retailer_id' => RETAILER_1,
        'sales_executive_id' => SE_1,
        'order_number' => 'SO/TEST/' . substr($id, -5),
        'status' => 'APPROVED',
        'order_date' => '2026-09-01 10:00:00',
        'total_amount' => '1000.00',
        'paid_amount' => '0.00',
        'payment_status' => 'UNPAID',
    ], $overrides));
}

function seedPayment(string $orderId, string $amount, string $paidOn, ?string $reversedAt = null): void
{
    Database::insert('payments', [
        'id' => \App\Support\Uuid::v4(),
        'tenant_id' => TENANT_A,
        'order_id' => $orderId,
        'retailer_id' => RETAILER_1,
        'received_by_id' => ADMIN_ID,
        'amount' => $amount,
        'method' => 'CASH',
        'paid_on' => $paidOn,
        'reversed_at' => $reversedAt,
        'created_at' => $paidOn,
    ]);
}

/** Vehicle Planning Phase 7G2 — minimal invoice row, needed only as credit_notes.invoice_id's own FK target (this bootstrap's orders otherwise never reference one). */
function seedInvoiceForOrder(string $invoiceId, string $orderId, string $totalAmount): void
{
    Database::insert('invoices', [
        'id' => $invoiceId, 'tenant_id' => TENANT_A, 'order_id' => $orderId, 'retailer_id' => RETAILER_1,
        'invoice_number' => 'INV-TEST-' . substr($invoiceId, -8), 'total_amount' => $totalAmount,
    ]);
}

/** Vehicle Planning Phase 7G2 — direct, test-only ISSUED credit note, mirroring test_credit_note_eligibility.php's own cnSeedCreditNote() convention exactly. */
function seedCreditNote(string $orderId, string $invoiceId, string $totalAmount, string $status = 'ISSUED'): void
{
    Database::insert('credit_notes', [
        'id' => \App\Support\Uuid::v4(), 'tenant_id' => TENANT_A, 'order_id' => $orderId, 'invoice_id' => $invoiceId,
        'retailer_id' => RETAILER_1, 'credit_note_number' => 'CN-TEST-' . substr(\App\Support\Uuid::v4(), -8),
        'status' => $status, 'total_amount' => $totalAmount, 'created_by_user_id' => ADMIN_ID,
    ]);
}

/** Refund register (2026-09-25) — a completed refund row, direct insert (the report only reads it). */
function seedRefund(string $orderId, string $amount, ?string $correctedAt = null): void
{
    Database::insert('refunds', [
        'id' => \App\Support\Uuid::v4(), 'tenant_id' => TENANT_A, 'order_id' => $orderId, 'retailer_id' => RETAILER_1,
        'amount' => $amount, 'payout_date' => '2026-09-06', 'method' => 'CASH', 'recorded_by_id' => ADMIN_ID,
        'reference' => 'CV-' . substr(\App\Support\Uuid::v4(), 0, 8), 'request_fingerprint' => str_repeat('0', 64),
        'idempotency_key' => \App\Support\Uuid::v4(), 'corrected_at' => $correctedAt,
        'corrected_by_id' => $correctedAt === null ? null : ADMIN_ID, 'correction_reason' => $correctedAt === null ? null : 'test',
    ]);
}

/**
 * PaymentReportController::summary() ends in Response::json()/exit() — the
 * same reason test_payment_index_subprocess.php exists for
 * PaymentController::index(): exit() would kill this test process too, so a
 * real subprocess runs it and this just shells out and captures its stdout.
 *
 * @param 'admin'|'exec1'|'exec2' $role
 */
function runSummary(string $role, array $queryParams = []): array
{
    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $script = escapeshellarg(__DIR__ . '/test_payment_report_subprocess.php');
    $query = escapeshellarg(http_build_query($queryParams));

    $output = shell_exec("$php -d display_errors=stderr $script " . escapeshellarg($role) . " $query 2>&1");

    $decoded = json_decode((string) $output, true);

    if (!is_array($decoded) || !isset($decoded['data'])) {
        throw new \RuntimeException('subprocess did not return the expected JSON envelope: ' . $output);
    }

    return $decoded['data'];
}
