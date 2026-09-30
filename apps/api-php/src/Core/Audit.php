<?php declare(strict_types=1);

namespace App\Core;

use App\Support\Uuid;

/** Who did what, when. Never allowed to break the action it records. */
final class Audit
{
    public static function record(
        string $action,
        string $entityType,
        ?string $entityId,
        string $description,
        ?array $changes = null,
    ): void {
        try {
            Database::insert('audit_logs', [
                'id' => Uuid::v4(),
                'tenant_id' => Auth::tenantId(),
                'user_id' => Auth::check() ? Auth::id() : null,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'description' => mb_substr($description, 0, 500),
                'changes' => $changes === null ? null : json_encode($changes),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (\Throwable $e) {
            // A failed audit write must not turn a successful save into an
            // error the user cannot act on.
            error_log('Audit write failed: ' . $e->getMessage());
        }
    }
}
