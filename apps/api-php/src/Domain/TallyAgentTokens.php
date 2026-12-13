<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Audit;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * The Tally agent's credential.
 *
 * The agent runs unattended on the office PC, so it does not sign in as a person: an admin creates a token on the
 * Tally Sync screen and pastes it into the agent's config.json. The token is shown once; only its SHA-256 is stored.
 * It reaches ONLY the two /tally-agent routes (poll, results) and only its own tenant's sync queue — never any user
 * route, because those check a JWT that this token is not. Revoking it takes effect on the agent's next request.
 */
final class TallyAgentTokens
{
    private const PREFIX = 'tly_';
    private const ONLINE_SECONDS = 180;

    /** @return array{token:string,agent:array<string,mixed>} the token itself is returned this once only */
    public static function create(string $tenantId, string $name, string $userId): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw HttpException::validation(['name' => ['Name the PC this agent runs on, e.g. "Office Tally PC" (up to 100 characters).']]);
        }
        $active = (int) Database::scalar('SELECT COUNT(*) FROM tally_agent_tokens WHERE tenant_id = :t AND revoked_at IS NULL', ['t' => $tenantId]);
        if ($active >= 5) {
            throw HttpException::businessRule('name', 'Revoke an unused agent token first (at most 5 at a time).');
        }

        $token = self::PREFIX . bin2hex(random_bytes(20));
        $id = Uuid::v4();
        Database::insert('tally_agent_tokens', [
            'id' => $id, 'tenant_id' => $tenantId, 'name' => $name, 'token_sha256' => hash('sha256', $token),
            'token_hint' => substr($token, -4), 'created_by_user_id' => $userId, 'created_at' => Clock::utc(),
        ]);
        Audit::record('created', 'tally_agent_token', $id, "Tally agent token \"$name\" created");

        return ['token' => $token, 'agent' => self::present(self::row($tenantId, $id))];
    }

    public static function revoke(string $tenantId, string $id, string $userId): array
    {
        if (!Uuid::isValid($id)) {
            throw HttpException::notFound('Agent token');
        }
        $row = self::row($tenantId, $id);
        if ($row['revoked_at'] !== null) {
            throw HttpException::conflict('This agent token is already revoked.');
        }
        Database::update('tally_agent_tokens', ['revoked_at' => Clock::utc(), 'revoked_by_user_id' => $userId],
            'id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId]);
        Audit::record('revoked', 'tally_agent_token', $id, "Tally agent token \"{$row['name']}\" revoked");

        return self::present(self::row($tenantId, $id));
    }

    /** @return list<array<string,mixed>> */
    public static function list(string $tenantId): array
    {
        return array_map([self::class, 'present'], Database::select(
            'SELECT * FROM tally_agent_tokens WHERE tenant_id = :t ORDER BY revoked_at IS NULL DESC, created_at DESC LIMIT 50', ['t' => $tenantId]));
    }

    /**
     * The token's row for a bearer token, or 401. Looked up by hash: the stored value is never compared to the secret.
     *
     * @return array<string,mixed>
     */
    public static function authenticate(?string $bearer): array
    {
        $bearer = trim((string) $bearer);
        if (preg_match('/^tly_[0-9a-f]{40}$/', $bearer) !== 1) {
            throw new HttpException('AGENT_TOKEN_INVALID', 'This Tally agent token is not valid. Create one on the Tally Sync screen.', 401);
        }
        $row = Database::selectOne(
            'SELECT a.* FROM tally_agent_tokens a JOIN tenants t ON t.id = a.tenant_id
              WHERE a.token_sha256 = :h AND a.revoked_at IS NULL AND t.is_active = 1',
            ['h' => hash('sha256', $bearer)]);
        if ($row === null) {
            throw new HttpException('AGENT_TOKEN_INVALID', 'This Tally agent token was revoked or does not exist. Create a new one on the Tally Sync screen.', 401);
        }

        return $row;
    }

    /** Written on every agent request, so the admin sees whether the agent and TallyPrime are alive. */
    public static function heartbeat(array $agent, array $info, array $tally, string $ip): void
    {
        $status = [
            'reachable' => ($tally['reachable'] ?? false) === true,
            'banner' => isset($tally['banner']) ? mb_substr((string) $tally['banner'], 0, 120) : null,
            'companies' => is_array($tally['companies'] ?? null) ? array_slice(array_map(static fn ($c): string => mb_substr((string) $c, 0, 120), $tally['companies']), 0, 20) : null,
            'error' => isset($tally['error']) ? mb_substr((string) $tally['error'], 0, 300) : null,
        ];
        Database::update('tally_agent_tokens', [
            'last_seen_at' => Clock::utc(),
            'last_seen_ip' => mb_substr($ip, 0, 45),
            'agent_version' => isset($info['version']) ? mb_substr((string) $info['version'], 0, 40) : null,
            'agent_host' => isset($info['hostname']) ? mb_substr((string) $info['hostname'], 0, 120) : null,
            'tally_status_json' => json_encode($status, JSON_UNESCAPED_UNICODE),
        ], 'id = :id', ['id' => $agent['id']]);
    }

    /** @return array<string,mixed> */
    private static function present(array $row): array
    {
        $seen = $row['last_seen_at'];
        $tally = json_decode((string) ($row['tally_status_json'] ?? ''), true) ?: null;

        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'tokenHint' => '…' . $row['token_hint'],
            'createdAt' => $row['created_at'],
            'revokedAt' => $row['revoked_at'],
            'lastSeenAt' => $seen,
            'online' => $row['revoked_at'] === null && $seen !== null && strtotime($seen . ' UTC') >= time() - self::ONLINE_SECONDS,
            'agentVersion' => $row['agent_version'],
            'agentHost' => $row['agent_host'],
            'lastSeenIp' => $row['last_seen_ip'],
            'tally' => $tally,
        ];
    }

    private static function row(string $tenantId, string $id): array
    {
        return Database::selectOne('SELECT * FROM tally_agent_tokens WHERE id = :id AND tenant_id = :t', ['id' => $id, 't' => $tenantId])
            ?? throw HttpException::notFound('Agent token');
    }
}
