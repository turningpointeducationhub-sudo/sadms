<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * The Tally sync queue: hands ready jobs to the agent, records what TallyPrime answered, and the admin's actions.
 *
 * Hand-out ("lease"): a job goes IN_FLIGHT with a random lease token for LEASE_SECONDS. The agent posts the XML to
 * TallyPrime and reports TallyPrime's raw answer with that token; SADMS — not the agent — reads the answer
 * (TallyXml::classify) and marks the job SYNCED, FAILED (TallyPrime refused it: needs the admin) or back to PENDING
 * (TallyPrime unreachable or the company not open: tried again later). If no answer comes back in time the job is
 * handed out again; the voucher's REMOTEID makes TallyPrime update the copy it already has instead of duplicating it.
 * If its document is cancelled before that, it may be in Tally: the planner asks the admin to check (CHECK_IN_TALLY).
 *
 * Everything here takes the tenant explicitly (from the agent token or the admin's session).
 */
final class TallySyncQueue
{
    public const LEASE_SECONDS = 900;
    public const MAX_BATCH = 25;
    private const BACKOFF_MINUTES = [1, 2, 5, 10, 15, 30];
    private const MAX_RESPONSE_BYTES = 262144;
    public const TYPE_GROUPS = [
        'MASTERS' => ['UNIT', 'LEDGER', 'STOCK_ITEM', 'PARTY'],
        'INVOICES' => ['SALES_INVOICE'],
        'CREDIT_NOTES' => ['CREDIT_NOTE'],
        'RECEIPTS' => ['RECEIPT'],
        'REFUNDS' => ['REFUND'],
        'CANCELLATIONS' => ['SALES_INVOICE_CANCEL', 'CREDIT_NOTE_CANCEL', 'RECEIPT_CANCEL', 'REFUND_CANCEL'],
    ];
    public const STATUSES = ['PENDING', 'IN_FLIGHT', 'SYNCED', 'FAILED', 'SKIPPED'];

    /**
     * One agent poll: plan new work, then hand out up to $capacity ready jobs (XML included).
     *
     * @param array{reachable?:bool,companies?:?array,banner?:?string} $tally what the agent found on the Tally PC
     * @return array{enabled:bool,message:?string,jobs:list<array>,more:bool}
     */
    public static function poll(array $agent, array $settings, array $tally, int $capacity): array
    {
        $tenantId = (string) $agent['tenant_id'];
        $blocked = TallySyncSettings::blockedReason($settings);
        if ($blocked !== null) {
            return ['enabled' => false, 'message' => $blocked, 'jobs' => [], 'more' => false];
        }
        if (($tally['reachable'] ?? false) !== true) {
            return ['enabled' => true, 'message' => 'TallyPrime is not reachable from the agent PC — open TallyPrime there.', 'jobs' => [], 'more' => false];
        }
        $companies = $tally['companies'] ?? null;
        if (is_array($companies) && $companies !== []) {
            $open = array_map(static fn ($c): string => mb_strtolower(trim((string) $c)), $companies);
            if (!in_array(mb_strtolower((string) $settings['companyName']), $open, true)) {
                return ['enabled' => true, 'message' => sprintf('The Tally company "%s" is not open in TallyPrime (open: %s).',
                    $settings['companyName'], implode(', ', array_map('strval', $companies))), 'jobs' => [], 'more' => false];
            }
        }

        if (!self::lock($tenantId)) {
            return ['enabled' => true, 'message' => 'Another sync request is being processed — trying again shortly.', 'jobs' => [], 'more' => true];
        }
        try {
            self::expireLeases($tenantId);
            $plan = TallySyncPlanner::run($tenantId, $settings);
            $jobs = self::lease($tenantId, (string) $agent['id'], $settings, $capacity);
        } finally {
            self::unlock($tenantId);
        }

        return ['enabled' => true, 'message' => null, 'jobs' => $jobs, 'more' => $plan['more'] || count($jobs) >= $capacity];
    }

    /** Admin "Sync now": plan without handing anything out. */
    public static function planNow(string $tenantId, array $settings): array
    {
        if (TallySyncSettings::blockedReason($settings) !== null && $settings['syncFromDate'] === null) {
            throw HttpException::businessRule('syncFromDate', 'Choose the first invoice date to send to Tally first.');
        }
        if (!self::lock($tenantId)) {
            throw HttpException::conflict('The agent is collecting work right now — try again in a moment.');
        }
        try {
            self::expireLeases($tenantId);

            return TallySyncPlanner::run($tenantId, $settings);
        } finally {
            self::unlock($tenantId);
        }
    }

    /** @return list<array{id:string,leaseToken:string,type:string,label:string,category:string,xml:string}> */
    private static function lease(string $tenantId, string $tokenId, array $settings, int $capacity): array
    {
        $now = Clock::utc();
        $off = [];
        foreach (['syncReceipts' => 'RECEIPT', 'syncCreditNotes' => 'CREDIT_NOTE', 'syncRefunds' => 'REFUND'] as $flag => $type) {
            if ($settings[$flag] !== true) {
                $off[] = "'$type'";
            }
        }
        $typeFilter = $off === [] ? '' : ' AND j.entity_type NOT IN (' . implode(', ', $off) . ')';

        $candidates = Database::select(
            "SELECT j.* FROM tally_sync_jobs j
              WHERE j.tenant_id = :t AND j.status = 'PENDING' AND (j.next_attempt_at IS NULL OR j.next_attempt_at <= :now) $typeFilter
                AND NOT EXISTS (SELECT 1 FROM tally_sync_job_deps d JOIN tally_sync_jobs dj ON dj.id = d.depends_on_job_id
                                 WHERE d.job_id = j.id AND dj.status IN ('PENDING', 'IN_FLIGHT', 'FAILED'))
              ORDER BY j.priority ASC, j.document_date ASC, j.seq_no ASC, j.created_at ASC, j.id ASC
              LIMIT " . ($capacity * 4),
            ['t' => $tenantId, 'now' => $now]);

        $out = [];
        foreach ($candidates as $job) {
            if (count($out) >= $capacity) {
                break;
            }
            if (in_array($job['entity_type'], TallySyncPlanner::MASTER_TYPES, true) && $settings['createMasters'] !== true) {
                // Queued while "create masters" was on, switched off since: honour the setting now, never send it.
                self::finish($job, 'SKIPPED', 'Not created by SADMS (setting "create masters" is off): it must already exist in Tally with exactly this name.', null, null, null);
                continue;
            }
            if (!in_array($job['entity_type'], TallySyncPlanner::MASTER_TYPES, true)) {
                $deps = TallySyncPlanner::requirements($job, $settings);
                TallySyncPlanner::setDeps((string) $job['id'], $deps);
                if (TallySyncPlanner::unmet($deps) !== []) {
                    continue;
                }
            }
            try {
                $built = TallyDocuments::build($job, $settings);
            } catch (TallyBlocked $e) {
                self::finish($job, 'FAILED', $e->getMessage(), $e->errorCode, null, null);
                continue;
            }
            $xml = TallyDocuments::envelope($built['report'], $built['objects'], $settings);
            $token = bin2hex(random_bytes(32));
            $meta = array_merge(json_decode((string) ($job['meta_json'] ?? ''), true) ?: [], $built['meta']);
            $updated = Database::update('tally_sync_jobs', [
                'status' => 'IN_FLIGHT', 'lease_token' => $token,
                'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS),
                'leased_by_token_id' => $tokenId, 'attempts' => (int) $job['attempts'] + 1, 'last_attempt_at' => $now,
                'request_sha256' => hash('sha256', $xml), 'request_gz' => gzdeflate($xml, 6),
                'meta_json' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE), 'updated_at' => $now,
            ], "id = :id AND tenant_id = :t AND status = 'PENDING'", ['id' => $job['id'], 't' => $tenantId]);
            if ($updated !== 1) {
                continue;
            }
            $out[] = ['id' => (string) $job['id'], 'leaseToken' => $token, 'type' => (string) $job['entity_type'],
                'label' => (string) $job['label'], 'category' => $built['category'], 'xml' => $xml];
        }

        return $out;
    }

    /**
     * What the agent reports for each job it was handed.
     *
     * @param list<array{jobId?:string,leaseToken?:string,transport?:string,response?:string,error?:string}> $results
     * @return list<array{jobId:string,status:string,message:string}>
     */
    public static function recordResults(array $agent, array $results): array
    {
        $out = [];
        foreach ($results as $result) {
            $out[] = self::recordResult((string) $agent['tenant_id'], is_array($result) ? $result : []);
        }

        return $out;
    }

    private static function recordResult(string $tenantId, array $r): array
    {
        $id = (string) ($r['jobId'] ?? '');
        $lease = (string) ($r['leaseToken'] ?? '');
        if (!Uuid::isValid($id) || $lease === '') {
            return ['jobId' => $id, 'status' => 'IGNORED', 'message' => 'Malformed result.'];
        }
        $job = Database::selectOne('SELECT * FROM tally_sync_jobs WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        if ($job === null) {
            return ['jobId' => $id, 'status' => 'IGNORED', 'message' => 'Unknown job.'];
        }
        // A late answer still counts while the job waits — and once its document was cancelled after this hand-out
        // (CHECK_IN_TALLY): TallyPrime's answer settles whether the voucher is in Tally (in Tally: SYNCED, and the planner
        // then sends its cancellation).
        $open = in_array($job['status'], ['IN_FLIGHT', 'PENDING'], true) || ($job['status'] === 'FAILED' && $job['error_code'] === 'CHECK_IN_TALLY');
        if ($job['lease_token'] === null || !hash_equals((string) $job['lease_token'], $lease) || !$open) {
            return ['jobId' => $id, 'status' => 'IGNORED', 'message' => 'This answer is for an earlier hand-out of the job; it was ignored.'];
        }

        if (($r['transport'] ?? '') !== 'OK') {
            $message = 'Could not reach TallyPrime: ' . mb_substr(trim((string) ($r['error'] ?? 'no answer')), 0, 300);
            self::retryLater($job, 'TALLY_UNREACHABLE', $message, null);

            return ['jobId' => $id, 'status' => 'PENDING', 'message' => $message];
        }

        $response = substr((string) ($r['response'] ?? ''), 0, self::MAX_RESPONSE_BYTES);
        $category = in_array($job['entity_type'], TallySyncPlanner::MASTER_TYPES, true) ? 'MASTER'
            : (in_array($job['entity_type'], TallyDocuments::CANCEL_OF, true) ? 'CANCEL' : 'VOUCHER');
        $c = TallyXml::classify($category, $response);

        if ($c['status'] === 'RETRY') {
            self::retryLater($job, (string) $c['code'], $c['message'], $response);

            return ['jobId' => $id, 'status' => 'PENDING', 'message' => $c['message']];
        }
        self::finish($job, $c['status'], $c['message'], $c['code'], TallyXml::summary($c['parsed']), $response);

        return ['jobId' => $id, 'status' => $c['status'], 'message' => $c['message']];
    }

    // ---- Admin ------------------------------------------------------------------------------------------------------

    /** FAILED or SKIPPED back to the queue. A skipped invoice that was already given to the CA is "Send anyway". */
    public static function retry(string $tenantId, string $jobId, string $userId): array
    {
        $job = self::find($tenantId, $jobId);
        if (!in_array($job['status'], ['FAILED', 'SKIPPED'], true)) {
            throw HttpException::conflict('Only a failed or skipped item can be queued again.');
        }
        Database::update('tally_sync_jobs', ['status' => 'PENDING', 'error_code' => null, 'next_attempt_at' => null,
            'status_reason' => 'Queued again by the admin.', 'resolved_by_user_id' => $userId, 'updated_at' => Clock::utc()],
            'id = :id AND tenant_id = :t', ['id' => $jobId, 't' => $tenantId]);
        TallySyncPlanner::setDeps($jobId, []);
        Audit::record('retried', 'tally_sync_job', $jobId, sprintf('Tally sync: %s queued again (was %s)', $job['label'], strtolower((string) $job['status'])));

        return self::detail($tenantId, $jobId, null);
    }

    public static function retryAllFailed(string $tenantId, string $userId): int
    {
        $ids = array_column(Database::select("SELECT id FROM tally_sync_jobs WHERE tenant_id = :t AND status = 'FAILED'", ['t' => $tenantId]), 'id');
        foreach ($ids as $id) {
            Database::update('tally_sync_jobs', ['status' => 'PENDING', 'error_code' => null, 'next_attempt_at' => null,
                'status_reason' => 'Queued again by the admin.', 'resolved_by_user_id' => $userId, 'updated_at' => Clock::utc()],
                "id = :id AND tenant_id = :t AND status = 'FAILED'", ['id' => $id, 't' => $tenantId]);
            TallySyncPlanner::setDeps((string) $id, []);
        }
        if ($ids !== []) {
            Audit::record('retried', 'tally_sync_job', null, sprintf('Tally sync: %d failed item(s) queued again', count($ids)));
        }

        return count($ids);
    }

    /** The admin handled it outside the agent (or a master already exists in Tally): never sent. */
    public static function skip(string $tenantId, string $jobId, string $reason, string $userId): array
    {
        $job = self::find($tenantId, $jobId);
        if (!in_array($job['status'], ['PENDING', 'FAILED'], true)) {
            throw HttpException::conflict('Only a waiting or failed item can be marked as handled outside the agent.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => ['Say why — for example "entered in Tally by the CA".']]);
        }
        Database::update('tally_sync_jobs', ['status' => 'SKIPPED', 'error_code' => 'SKIPPED_BY_ADMIN', 'next_attempt_at' => null,
            'status_reason' => 'Handled outside the agent: ' . mb_substr($reason, 0, 400), 'resolved_by_user_id' => $userId, 'updated_at' => Clock::utc()],
            'id = :id AND tenant_id = :t', ['id' => $jobId, 't' => $tenantId]);
        Audit::record('skipped', 'tally_sync_job', $jobId, sprintf('Tally sync: %s marked as handled outside the agent — %s', $job['label'], mb_substr($reason, 0, 200)));

        return self::detail($tenantId, $jobId, null);
    }

    /**
     * Point a party or stock item at a different Tally name (e.g. the ledger the CA already keeps under another
     * name). Vouchers already in Tally keep the old name; later ones use the new one.
     */
    public static function rename(string $tenantId, string $jobId, string $name, string $userId, array $settings): array
    {
        $job = self::find($tenantId, $jobId);
        if (!in_array($job['entity_type'], ['PARTY', 'STOCK_ITEM'], true)) {
            throw HttpException::businessRule('name', 'Only a party ledger or stock item name can be changed here. Ledger names are in the settings.');
        }
        if ($job['status'] === 'IN_FLIGHT') {
            throw HttpException::conflict('This item is being sent to Tally right now — try again in a minute.');
        }
        $name = TallySyncPlanner::cleanName($name);
        if ($name === '') {
            throw HttpException::validation(['name' => ['Enter the name exactly as it is (or should be) in Tally.']]);
        }
        $types = $job['entity_type'] === 'PARTY' ? ['PARTY', 'LEDGER'] : ['STOCK_ITEM'];
        [$in, $params] = TallySyncPlanner::inList($types, 'ty');
        $taken = Database::scalar("SELECT label FROM tally_sync_jobs WHERE tenant_id = :t AND entity_type IN ($in) AND tally_name = :n AND id <> :id LIMIT 1",
            $params + ['t' => $tenantId, 'n' => $name, 'id' => $jobId]);
        if ($taken !== null || ($job['entity_type'] === 'PARTY' && in_array(mb_strtolower($name), array_map('mb_strtolower', TallySyncPlanner::configuredLedgerNames($settings)), true))) {
            throw HttpException::validation(['name' => ['Another party, item or ledger already uses this name in Tally.']]);
        }
        $status = $settings['createMasters'] === true ? 'PENDING' : 'SKIPPED';
        Database::update('tally_sync_jobs', ['tally_name' => $name, 'label' => mb_substr($name, 0, 200), 'status' => $status, 'error_code' => null,
            'next_attempt_at' => null, 'status_reason' => 'Tally name changed by the admin.', 'resolved_by_user_id' => $userId, 'updated_at' => Clock::utc()],
            'id = :id AND tenant_id = :t', ['id' => $jobId, 't' => $tenantId]);
        Audit::record('renamed', 'tally_sync_job', $jobId, sprintf('Tally sync: "%s" now maps to Tally name "%s"', $job['tally_name'], $name),
            ['from' => $job['tally_name'], 'to' => $name]);

        return self::detail($tenantId, $jobId, null);
    }

    /** One job with what was sent, what TallyPrime answered, and what it is waiting for. A never-sent job gets a preview. */
    public static function detail(string $tenantId, string $jobId, ?array $settings): array
    {
        $job = self::find($tenantId, $jobId);
        $out = self::present($job);
        $out['request'] = $job['request_gz'] !== null ? (string) gzinflate((string) $job['request_gz']) : null;
        $out['response'] = $job['response_gz'] !== null ? (string) gzinflate((string) $job['response_gz']) : null;
        $out['preview'] = null;
        $out['previewError'] = null;
        if ($out['request'] === null && $settings !== null && $job['status'] !== 'SKIPPED') {
            try {
                $built = TallyDocuments::build($job, $settings);
                $out['preview'] = TallyDocuments::envelope($built['report'], $built['objects'], $settings);
            } catch (TallyBlocked $e) {
                $out['previewError'] = $e->getMessage();
            }
        }
        $out['dependsOn'] = array_map(static fn (array $d): array => ['id' => $d['id'], 'type' => $d['entity_type'], 'label' => $d['label'], 'status' => $d['status']],
            Database::select('SELECT j.id, j.entity_type, j.label, j.status FROM tally_sync_job_deps d JOIN tally_sync_jobs j ON j.id = d.depends_on_job_id
                               WHERE d.job_id = :id ORDER BY j.priority, j.label', ['id' => $jobId]));

        return $out;
    }

    /**
     * @return array{items:list<array>,total:int,page:int,perPage:int}
     */
    public static function list(string $tenantId, ?string $status, ?string $group, ?string $q, int $page, int $perPage = 50): array
    {
        $where = 'j.tenant_id = :t';
        $params = ['t' => $tenantId];
        if ($status !== null) {
            if (!in_array($status, self::STATUSES, true)) {
                throw HttpException::validation(['status' => ['Unknown status.']]);
            }
            $where .= ' AND j.status = :s';
            $params['s'] = $status;
        }
        if ($group !== null) {
            if (!isset(self::TYPE_GROUPS[$group])) {
                throw HttpException::validation(['type' => ['Unknown type.']]);
            }
            [$in, $typeParams] = TallySyncPlanner::inList(self::TYPE_GROUPS[$group], 'g');
            $where .= " AND j.entity_type IN ($in)";
            $params += $typeParams;
        }
        if ($q !== null && trim($q) !== '') {
            $where .= ' AND (j.label LIKE :q OR j.voucher_number LIKE :q2 OR j.tally_name LIKE :q3)';
            $like = '%' . addcslashes(trim($q), '%_\\') . '%';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        $page = max(1, $page);
        $total = (int) Database::scalar("SELECT COUNT(*) FROM tally_sync_jobs j WHERE $where", $params);
        $rows = Database::select(
            "SELECT j.* FROM tally_sync_jobs j WHERE $where
              ORDER BY FIELD(j.status, 'FAILED', 'IN_FLIGHT', 'PENDING', 'SYNCED', 'SKIPPED'), j.updated_at DESC, j.id
              LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $params);

        $items = array_map([self::class, 'present'], $rows);
        $pendingIds = array_column(array_filter($rows, static fn (array $r): bool => $r['status'] === 'PENDING'), 'id');
        if ($pendingIds !== []) {
            [$in, $p] = TallySyncPlanner::inList($pendingIds, 'w');
            $waiting = [];
            foreach (Database::select("SELECT d.job_id, j.label, j.status FROM tally_sync_job_deps d JOIN tally_sync_jobs j ON j.id = d.depends_on_job_id
                                        WHERE d.job_id IN ($in) AND j.status IN ('PENDING', 'IN_FLIGHT', 'FAILED')", $p) as $w) {
                $waiting[$w['job_id']][] = ['label' => $w['label'], 'status' => $w['status']];
            }
            foreach ($items as &$item) {
                $item['waitingFor'] = $waiting[$item['id']] ?? [];
            }
            unset($item);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** Counts, agents and the last activity — the status screen in one read. */
    public static function summary(string $tenantId): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $byGroup = [];
        foreach (array_keys(self::TYPE_GROUPS) as $g) {
            $byGroup[$g] = array_fill_keys(self::STATUSES, 0);
        }
        foreach (Database::select('SELECT entity_type, status, COUNT(*) AS n FROM tally_sync_jobs WHERE tenant_id = :t GROUP BY entity_type, status', ['t' => $tenantId]) as $row) {
            $counts[$row['status']] += (int) $row['n'];
            foreach (self::TYPE_GROUPS as $g => $types) {
                if (in_array($row['entity_type'], $types, true)) {
                    $byGroup[$g][$row['status']] += (int) $row['n'];
                }
            }
        }
        $last = Database::selectOne("SELECT label, synced_at FROM tally_sync_jobs WHERE tenant_id = :t AND status = 'SYNCED' ORDER BY synced_at DESC LIMIT 1", ['t' => $tenantId]);

        return [
            'counts' => $counts,
            'byType' => $byGroup,
            'lastSynced' => $last === null ? null : ['label' => $last['label'], 'at' => $last['synced_at']],
            'agents' => TallyAgentTokens::list($tenantId),
        ];
    }

    /**
     * A single Import Data file of waiting masters or vouchers, for a hand import into a SCRATCH Tally company before
     * going live (Gateway of Tally > Import > Masters / Transactions). Read-only: nothing is marked as sent.
     *
     * @return array{xml:string,count:int,skipped:list<array{label:string,reason:string}>}
     */
    public static function testFile(string $tenantId, array $settings, string $kind): array
    {
        if (!in_array($kind, ['masters', 'vouchers'], true)) {
            throw HttpException::validation(['kind' => ['Choose masters or vouchers.']]);
        }
        if ((string) $settings['companyName'] === '') {
            throw HttpException::businessRule('companyName', 'Enter the Tally company name in the settings first.');
        }
        $masterTypes = "'" . implode("', '", TallySyncPlanner::MASTER_TYPES) . "'";
        $typeCondition = $kind === 'masters' ? "entity_type IN ($masterTypes)" : "entity_type NOT IN ($masterTypes)";
        $rows = Database::select("SELECT * FROM tally_sync_jobs WHERE tenant_id = :t AND status IN ('PENDING', 'FAILED') AND $typeCondition
                                   ORDER BY priority, document_date, seq_no, created_at LIMIT 200", ['t' => $tenantId]);
        $objects = [];
        $skipped = [];
        foreach ($rows as $job) {
            try {
                $built = TallyDocuments::build($job, $settings);
                $objects[] = '<!-- ' . str_replace('--', '-', (string) $job['label']) . " -->\n" . $built['objects'];
            } catch (TallyBlocked $e) {
                $skipped[] = ['label' => (string) $job['label'], 'reason' => $e->getMessage()];
            }
        }

        return ['xml' => TallyDocuments::envelope($kind === 'masters' ? 'All Masters' : 'Vouchers', implode("\n", $objects), $settings),
            'count' => count($objects), 'skipped' => $skipped];
    }

    // ---- Internals ------------------------------------------------------------------------------------------------

    private static function finish(array $job, string $status, string $message, ?string $code, ?string $summary, ?string $response): void
    {
        $now = Clock::utc();
        $data = ['status' => $status, 'status_reason' => mb_substr($message, 0, 1000), 'error_code' => $status === 'SYNCED' ? null : $code,
            'next_attempt_at' => null, 'lease_expires_at' => null, 'updated_at' => $now];
        if ($summary !== null) {
            $data['tally_result'] = mb_substr($summary, 0, 500);
        }
        if ($response !== null) {
            $data['response_gz'] = gzdeflate($response, 6);
        }
        if ($status === 'SYNCED') {
            $data['synced_at'] = $now;
        }
        Database::update('tally_sync_jobs', $data, 'id = :id AND tenant_id = :t', ['id' => $job['id'], 't' => $job['tenant_id']]);
    }

    private static function retryLater(array $job, string $code, string $message, ?string $response): void
    {
        $attempts = max(1, (int) $job['attempts']);
        $minutes = self::BACKOFF_MINUTES[min($attempts, count(self::BACKOFF_MINUTES)) - 1];
        $data = ['status' => 'PENDING', 'status_reason' => mb_substr($message, 0, 1000), 'error_code' => $code,
            'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $minutes * 60), 'lease_expires_at' => null, 'updated_at' => Clock::utc()];
        if ($response !== null) {
            $data['response_gz'] = gzdeflate($response, 6);
        }
        Database::update('tally_sync_jobs', $data, 'id = :id AND tenant_id = :t', ['id' => $job['id'], 't' => $job['tenant_id']]);
    }

    /** Hand-outs the agent never answered go back to the queue. The lease token is kept, so a late answer still counts. */
    private static function expireLeases(string $tenantId): void
    {
        Database::run(
            "UPDATE tally_sync_jobs SET status = 'PENDING', lease_expires_at = NULL, updated_at = :now,
                    status_reason = 'The agent did not report back in time — it will be sent again (TallyPrime keeps one copy).'
              WHERE tenant_id = :t AND status = 'IN_FLIGHT' AND lease_expires_at < :now2",
            ['t' => $tenantId, 'now' => Clock::utc(), 'now2' => Clock::utc()]);
    }

    private static function find(string $tenantId, string $jobId): array
    {
        if (!Uuid::isValid($jobId)) {
            throw HttpException::notFound('Sync item');
        }
        $job = Database::selectOne('SELECT * FROM tally_sync_jobs WHERE id = :id AND tenant_id = :t', ['id' => $jobId, 't' => $tenantId]);

        return $job ?? throw HttpException::notFound('Sync item');
    }

    /** @return array<string,mixed> */
    private static function present(array $job): array
    {
        return [
            'id' => $job['id'],
            'type' => $job['entity_type'],
            'label' => $job['label'],
            'tallyName' => $job['tally_name'],
            'voucherNumber' => $job['voucher_number'],
            'documentDate' => $job['document_date'],
            'amount' => $job['amount'],
            'status' => $job['status'],
            'statusReason' => $job['status_reason'],
            'errorCode' => $job['error_code'],
            'attempts' => (int) $job['attempts'],
            'nextAttemptAt' => $job['next_attempt_at'],
            'lastAttemptAt' => $job['last_attempt_at'],
            'syncedAt' => $job['synced_at'],
            'tallyResult' => $job['tally_result'],
            'createdAt' => $job['created_at'],
            'updatedAt' => $job['updated_at'],
        ];
    }

    private static function lock(string $tenantId): bool
    {
        return (int) Database::scalar('SELECT GET_LOCK(:n, 5)', ['n' => 'sadms_tally_' . $tenantId]) === 1;
    }

    private static function unlock(string $tenantId): void
    {
        Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => 'sadms_tally_' . $tenantId]);
    }
}
