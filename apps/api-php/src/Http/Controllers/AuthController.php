<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Clock;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Jwt;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Support\Uuid;

final class AuthController
{
    private const ACCESS_TTL = 900;              // 15 minutes
    private const REFRESH_TTL = 60 * 60 * 24 * 30;

    public function login(Request $request): never
    {
        $data = Validator::validate($request->all(), [
            'identifier' => 'required|string|max:191',
            'password' => 'required|string|max:200',
            'tenantSlug' => 'nullable|string|max:80',
        ]);

        $identifier = strtolower(trim($data['identifier']));
        $isEmail = str_contains($identifier, '@');

        $this->assertNotLocked($identifier, $request->ip());

        /*
         * An email is unique only WITHIN a tenant, so the same address can
         * legitimately exist in two organisations. Fetch all matches rather
         * than one: silently signing someone into an arbitrary organisation
         * puts them in a real account holding none of their own data.
         */
        $sql = 'SELECT u.*, t.slug AS tenant_slug, t.is_active AS tenant_active,
                       se.id AS sales_executive_id, se.is_active AS exec_active,
                       r.id AS retailer_id, r.allow_direct_ordering,
                       d.id AS driver_id, d.is_active AS driver_active
                  FROM users u
                  JOIN tenants t ON t.id = u.tenant_id
                  LEFT JOIN sales_executives se ON se.user_id = u.id AND se.deleted_at IS NULL
                  LEFT JOIN retailers r         ON r.user_id  = u.id AND r.deleted_at IS NULL
                  LEFT JOIN drivers d           ON d.user_id  = u.id AND d.deleted_at IS NULL
                 WHERE u.deleted_at IS NULL AND ' . ($isEmail ? 'u.email = :id' : 'u.phone = :id');

        $params = ['id' => $identifier];

        if (!empty($data['tenantSlug'])) {
            $sql .= ' AND t.slug = :slug';
            $params['slug'] = $data['tenantSlug'];
        }

        $candidates = Database::select($sql . ' ORDER BY u.created_at ASC', $params);

        if (count($candidates) > 1) {
            $this->recordAttempt($identifier, $request->ip(), false);

            throw HttpException::businessRule(
                'tenantSlug',
                'This sign-in is registered with more than one organisation. Add the organisation: '
                . implode(', ', array_column($candidates, 'tenant_slug')) . '.'
            );
        }

        $user = $candidates[0] ?? null;

        // Always run a hash comparison, even with no user, so a missing account
        // and a wrong password take the same amount of time.
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringforsalt0000000000000000000000000000000';
        $matches = password_verify($data['password'], $hash);

        if ($user === null || !$matches) {
            $this->recordAttempt($identifier, $request->ip(), false);

            // Identical text either way, so the response cannot be used to
            // discover which addresses are registered.
            throw HttpException::unauthorized('The credentials you entered are incorrect.');
        }

        if ($user['status'] !== 'ACTIVE') {
            $this->recordAttempt($identifier, $request->ip(), false);
            throw HttpException::forbidden('This account has been disabled. Please contact your administrator.');
        }

        if ((int) $user['tenant_active'] !== 1) {
            throw HttpException::forbidden('This organisation account is inactive.');
        }

        // A retailer login is only valid while the portal is switched on, so
        // turning it off actually revokes access rather than hiding a menu.
        if ($user['role'] === 'RETAILER' && (int) ($user['allow_direct_ordering'] ?? 0) !== 1) {
            $this->recordAttempt($identifier, $request->ip(), false);
            throw HttpException::forbidden('Online ordering is not enabled for your account.');
        }

        if ($user['role'] === 'SALES_EXECUTIVE'
            && $user['sales_executive_id'] !== null
            && (int) $user['exec_active'] !== 1) {
            throw HttpException::forbidden('Your account is no longer active.');
        }

        if ($user['role'] === 'DRIVER'
            && $user['driver_id'] !== null
            && (int) $user['driver_active'] !== 1) {
            throw HttpException::forbidden('Your account is no longer active.');
        }

        $this->recordAttempt($identifier, $request->ip(), true);

        Database::update('users', ['last_login_at' => Clock::utc()], 'id = :id', ['id' => $user['id']]);

        /*
         * One device for field staff: signing in here ends every other session
         * this user has. Newest wins deliberately — the alternative refuses
         * the new sign-in, and then a lost or replaced phone locks a rep out
         * of their round until somebody in the office clears it by hand.
         *
         * Done before the new session is created, so it cannot revoke itself.
         */
        if (self::isSingleDevice($user['role'])) {
            Database::update(
                'refresh_tokens',
                ['revoked_at' => Clock::utc()],
                'user_id = :uid AND revoked_at IS NULL',
                ['uid' => $user['id']]
            );
        }

        $sessionId = Uuid::v4();

        Response::json([
            'accessToken' => $this->issueAccess($user, $sessionId),
            'refreshToken' => $this->issueRefresh($user['id'], $request, $sessionId),
            'user' => $this->publicUser($user),
        ]);
    }

    public function me(Request $request): never
    {
        Response::json($this->publicUser(Auth::user()));
    }

    public function refresh(Request $request): never
    {
        $token = $request->input('refreshToken') ?? ($_COOKIE['sfa_refresh'] ?? null);

        if (!is_string($token) || $token === '') {
            throw HttpException::unauthorized('No refresh token supplied.');
        }

        /*
         * Fetched without filtering on revoked_at, so a token that WAS valid
         * can be told apart from one that never existed. Both are refused —
         * but only one of them is worth explaining, and "your session expired"
         * in front of someone whose login was taken over by a colleague sends
         * them to reset a password that was never the problem.
         */
        $row = Database::selectOne(
            'SELECT rt.*, u.role AS user_role FROM refresh_tokens rt
               JOIN users u ON u.id = rt.user_id
              WHERE rt.token_hash = :hash',
            ['hash' => hash('sha256', $token)]
        );

        $usable = $row !== null
            && $row['revoked_at'] === null
            && strtotime((string) $row['expires_at']) > time();

        if (!$usable) {
            // Revoked while a newer session of a single-device account is
            // live: this token was displaced by another device, not aged out.
            if ($row !== null
                && $row['revoked_at'] !== null
                && self::isSingleDevice((string) $row['user_role'])
                && Database::selectOne(
                    'SELECT 1 FROM refresh_tokens
                      WHERE user_id = :uid AND session_id <> :sid
                        AND revoked_at IS NULL AND expires_at > NOW()
                      LIMIT 1',
                    ['uid' => $row['user_id'], 'sid' => (string) $row['session_id']]
                ) !== null
            ) {
                throw HttpException::sessionTakenOver();
            }

            throw HttpException::unauthorized('Your session has expired. Please sign in again.');
        }

        $user = Database::selectOne(
            'SELECT u.*, se.id AS sales_executive_id, r.id AS retailer_id, d.id AS driver_id,
                    (SELECT ro.allow_direct_ordering FROM retailers ro
                      WHERE ro.user_id = u.id AND ro.deleted_at IS NULL LIMIT 1) AS retailer_portal_enabled
               FROM users u
               LEFT JOIN sales_executives se ON se.user_id = u.id
               LEFT JOIN retailers r ON r.user_id = u.id
               LEFT JOIN drivers d ON d.user_id = u.id
              WHERE u.id = :id AND u.deleted_at IS NULL',
            ['id' => $row['user_id']]
        );

        if ($user === null || $user['status'] !== 'ACTIVE') {
            throw HttpException::unauthorized('This account is no longer active.');
        }

        // A refresh token must not outlive the portal switch either (P25, finding S3).
        if (!self::retailerPortalOpen($user)) {
            throw HttpException::unauthorized('Online ordering is not enabled for your account.');
        }

        // Rotation: the presented token is revoked as it is exchanged, so a
        // stolen token stops working the moment the real user refreshes.
        Database::update('refresh_tokens', ['revoked_at' => Clock::utc()], 'id = :id', ['id' => $row['id']]);

        /*
         * The user object is part of this response, not just the tokens.
         *
         * A page reload restores the session through this endpoint rather than
         * through /auth/login, and the client sets its whole auth state from
         * what comes back. Returning only the tokens leaves it "authenticated"
         * with an undefined user — so `user.role` is undefined, every
         * navigation item filters itself out, and the sidebar renders empty
         * while the page around it works perfectly. It looks like a layout
         * bug and is actually a missing field.
         */
        // The rotated token continues the same session, so the device keeps
        // one identity across every exchange.
        $sessionId = $row['session_id'] ?? Uuid::v4();

        Response::json([
            'accessToken' => $this->issueAccess($user, $sessionId),
            'refreshToken' => $this->issueRefresh($user['id'], $request, $sessionId),
            'user' => $this->publicUser($user),
        ]);
    }

    public function logout(Request $request): never
    {
        $token = $request->input('refreshToken') ?? ($_COOKIE['sfa_refresh'] ?? null);

        if (is_string($token) && $token !== '') {
            Database::update(
                'refresh_tokens',
                ['revoked_at' => Clock::utc()],
                'token_hash = :hash AND revoked_at IS NULL',
                ['hash' => hash('sha256', $token)]
            );
        }

        Response::json(['message' => 'Signed out.']);
    }

    public function logoutAll(Request $request): never
    {
        Database::update(
            'refresh_tokens',
            ['revoked_at' => Clock::utc()],
            'user_id = :uid AND revoked_at IS NULL',
            ['uid' => Auth::id()]
        );

        Response::json(['message' => 'Signed out of every device.']);
    }

    public function changePassword(Request $request): never
    {
        $data = Validator::validate($request->all(), [
            'currentPassword' => 'required|string',
            'newPassword' => 'required|string|min:10|max:200',
            'passwordConfirmation' => 'required|string',
        ]);

        if ($data['newPassword'] !== $data['passwordConfirmation']) {
            throw HttpException::businessRule('passwordConfirmation', 'The two passwords do not match.');
        }

        $user = Auth::user();

        if (!password_verify($data['currentPassword'], $user['password_hash'])) {
            throw HttpException::businessRule('currentPassword', 'Your current password is incorrect.');
        }

        Database::update('users', [
            'password_hash' => password_hash($data['newPassword'], PASSWORD_BCRYPT),
            'must_change_password' => 0,
        ], 'id = :id', ['id' => $user['id']]);

        // Every other session is dropped: a password change is the action
        // someone takes when they believe a session is compromised.
        Database::update(
            'refresh_tokens',
            ['revoked_at' => Clock::utc()],
            'user_id = :uid AND revoked_at IS NULL',
            ['uid' => $user['id']]
        );

        Response::json(['message' => 'Your password has been updated. Please sign in again.']);
    }

    // -----------------------------------------------------------------

    /**
     * Roles held to one device at a time.
     *
     * Field staff and retailer portal logins. Administrators are deliberately
     * left out: an admin legitimately works from a desktop and a laptop at
     * once, and an office that cannot do that is an office that shares one
     * login instead — the opposite of what this is for.
     */
    private const SINGLE_DEVICE_ROLES = ['SALES_EXECUTIVE', 'RETAILER'];

    public static function isSingleDevice(string $role): bool
    {
        return in_array($role, self::SINGLE_DEVICE_ROLES, true);
    }

    /**
     * A retailer login works only while its shop exists and "Enable retailer portal login" is on — the rule login()
     * applies, reused by every authenticated request and by refresh() so existing sessions obey it too (P25, S3).
     * Expects `retailer_portal_enabled` (NULL when the shop is deleted or has no row). Other roles: always true.
     */
    public static function retailerPortalOpen(array $user): bool
    {
        return ($user['role'] ?? null) !== 'RETAILER' || (int) ($user['retailer_portal_enabled'] ?? 0) === 1;
    }

    private function issueAccess(array $user, string $sessionId): string
    {
        return Jwt::issue([
            'sub' => $user['id'],
            'tid' => $user['tenant_id'],
            'role' => $user['role'],
            // Names the sign-in this token belongs to. Checked on every
            // request for single-device roles, so revoking the session ends
            // the access token too rather than leaving it valid for its
            // remaining minutes.
            'sid' => $sessionId,
        ], self::ACCESS_TTL);
    }

    /**
     * @param string|null $sessionId Continue an existing session, or null to
     *                               begin one. Rotation must continue, or a
     *                               device changes identity every refresh.
     */
    private function issueRefresh(string $userId, Request $request, ?string $sessionId = null): string
    {
        // Opaque and random, not a JWT: this must be revocable instantly,
        // which a self-contained token is not.
        $token = bin2hex(random_bytes(32));

        Database::insert('refresh_tokens', [
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'session_id' => $sessionId ?? Uuid::v4(),
            'expires_at' => Clock::utcIn(self::REFRESH_TTL),
            'user_agent' => $request->userAgent(),
            'ip_address' => $request->ip(),
        ]);

        setcookie('sfa_refresh', $token, [
            'expires' => time() + self::REFRESH_TTL,
            'path' => '/',
            'secure' => Config::isProduction(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        return $token;
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => $user['id'],
            'tenantId' => $user['tenant_id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'role' => $user['role'],
            'status' => $user['status'],
            'avatarUrl' => $user['avatar_url'] ?? null,
            'mustChangePassword' => (bool) $user['must_change_password'],
            'salesExecutiveId' => $user['sales_executive_id'] ?? null,
            'retailerId' => $user['retailer_id'] ?? null,
            'driverId' => $user['driver_id'] ?? null,
        ];
    }

    private function recordAttempt(string $identifier, string $ip, bool $successful): void
    {
        Database::insert('login_attempts', [
            'id' => Uuid::v4(),
            'identifier' => $identifier,
            'ip_address' => $ip,
            'successful' => $successful ? 1 : 0,
        ]);
    }

    /**
     * Per-account and per-IP throttling, backed by a table.
     *
     * An in-memory counter is defeated by simply reconnecting, and on shared
     * hosting there is no shared memory between requests at all.
     */
    private function assertNotLocked(string $identifier, string $ip): void
    {
        $max = (int) (Config::get('LOGIN_MAX_ATTEMPTS', '5') ?? 5);
        $windowMinutes = (int) (Config::get('LOGIN_WINDOW_MINUTES', '15') ?? 15);

        $failures = (int) Database::scalar(
            'SELECT COUNT(*) FROM login_attempts
              WHERE successful = 0
                AND created_at > DATE_SUB(NOW(), INTERVAL :mins MINUTE)
                AND (identifier = :id OR ip_address = :ip)',
            ['mins' => $windowMinutes, 'id' => $identifier, 'ip' => $ip]
        );

        if ($failures >= $max) {
            throw new HttpException(
                'TOO_MANY_REQUESTS',
                "Too many failed attempts. Try again in {$windowMinutes} minutes.",
                429
            );
        }
    }
}
