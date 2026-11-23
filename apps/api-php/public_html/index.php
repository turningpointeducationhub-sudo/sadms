<?php declare(strict_types=1);

/**
 * Front controller.
 *
 * Everything under /api/v1 arrives here via .htaccess. The React build is
 * served as static files by Apache and never touches PHP.
 */

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Jwt;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Http\Controllers\AuthController;

require dirname(__DIR__) . '/src/autoload.php';

/*
 * The web root, settled rather than guessed.
 *
 * This file IS the document root, whatever the host chose to call it — Docker
 * serves `public/`, Hostinger serves `public_html/`. Anything writing a file
 * that must later be fetched over HTTP reads this instead of assuming a name.
 */
define('APP_PUBLIC_DIR', __DIR__);

Config::load(dirname(__DIR__) . '/.env');

// Errors are never printed: a stack trace names tables and file paths, which
// hands an attacker a free map of the application.
ini_set('display_errors', '0');
error_reporting(E_ALL);

// UTC everywhere. Local time is a presentation concern, applied explicitly
// via App\Support\Clock — never baked into what gets stored.
date_default_timezone_set('UTC');

$request = new Request();

// ---- CORS -------------------------------------------------------------
// Same-origin in production (Apache serves both), so this matters only when
// the React dev server runs on a different port.
$allowed = array_filter(array_map('trim', explode(',', Config::get('CORS_ORIGIN', '') ?? '')));
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '' && in_array($origin, $allowed, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

// A preflight must be answered before authentication, or every authenticated
// request fails in the browser with a CORS error the server log never shows.
if ($request->method() === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$router = new Router();
require dirname(__DIR__) . '/src/routes.php';

try {
    $route = $router->match($request->method(), $request->path());

    if ($route === null) {
        throw HttpException::notFound('Route ' . $request->method() . ' ' . $request->path());
    }

    // ---- Authentication ------------------------------------------------
    // Routes declare `roles: []` to opt out (login, refresh, file delivery).
    if ($route['roles'] !== []) {
        $claims = Jwt::verify($request->bearerToken());

        if ($claims === null) {
            throw HttpException::unauthorized('Your session has expired. Please sign in again.');
        }

        $user = Database::selectOne(
            'SELECT u.*, se.id AS sales_executive_id, r.id AS retailer_id, d.id AS driver_id,
                    r.allow_direct_ordering AS retailer_portal_enabled
               FROM users u
               LEFT JOIN sales_executives se ON se.user_id = u.id AND se.deleted_at IS NULL
               LEFT JOIN retailers r         ON r.user_id  = u.id AND r.deleted_at IS NULL
               LEFT JOIN drivers d           ON d.user_id  = u.id AND d.deleted_at IS NULL
              WHERE u.id = :id AND u.deleted_at IS NULL',
            ['id' => $claims['sub'] ?? '']
        );

        if ($user === null || $user['status'] !== 'ACTIVE') {
            throw HttpException::unauthorized('This account is no longer active.');
        }

        // Same rule sign-in applies, checked on every request so switching the portal off (or deleting the shop)
        // takes effect at once for a retailer who is already signed in (P25, finding S3).
        if (!AuthController::retailerPortalOpen($user)) {
            throw HttpException::unauthorized('Online ordering is not enabled for your account.');
        }

        /*
         * Single-device enforcement.
         *
         * Revoking the refresh token alone would not end the other device's
         * access for up to fifteen minutes — long enough for two people to
         * work a shared login in turns. So the access token names its session
         * and the session is checked here, on every request, which makes the
         * sign-out immediate.
         *
         * The cost is one indexed lookup, and only for the roles that are
         * limited. Tokens issued before this existed carry no `sid`, so those
         * users sign in once more — the alternative is a hole that stays open
         * for the thirty-day life of an old refresh token.
         */
        if (AuthController::isSingleDevice($user['role'])) {
            $sessionId = $claims['sid'] ?? null;

            $alive = is_string($sessionId) && $sessionId !== '' && Database::selectOne(
                'SELECT 1 FROM refresh_tokens
                  WHERE session_id = :sid AND user_id = :uid
                    AND revoked_at IS NULL AND expires_at > NOW()
                  LIMIT 1',
                ['sid' => $sessionId, 'uid' => $user['id']]
            ) !== null;

            if (!$alive) {
                throw HttpException::sessionTakenOver();
            }
        }

        Auth::set($user);

        // An administrator-set password is single-use. Everything except the
        // change-password endpoint refuses until it has been replaced.
        if ((int) $user['must_change_password'] === 1
            && $request->path() !== '/auth/change-password') {
            throw HttpException::forbidden('You must change your password before continuing.');
        }

        if (!in_array('*', $route['roles'], true)
            && !in_array($user['role'], $route['roles'], true)) {
            throw HttpException::forbidden('Your role does not permit that.');
        }
    }

    ($route['handler'])($request, $route['params']);
} catch (HttpException $e) {
    Response::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
} catch (\PDOException $e) {
    /*
     * Database constraints are business rules the schema happens to enforce.
     * Returned raw they are both unreadable and a free schema dump — the
     * message names the table, the column and the index.
     */
    $message = $e->getMessage();

    /*
     * 1062: duplicate entry for a unique key.
     *
     * The index name is mapped to the form field it belongs to, so the message
     * lands on the right input. Deriving the field from the index name alone
     * does not work — `uq_tax_rates_rate` yielded the field "tax rates rate",
     * and the user was told "That Tax rates rate is already in use."
     */
    if (str_contains($message, '1062')) {
        /** @var array<string,array{0:string,1:string}> index => [field, message] */
        $known = [
            'uq_tax_rates_rate' => ['rate', 'A GST rate with this percentage already exists.'],
            'uq_products_sku' => ['sku', 'That SKU already belongs to another product.'],
            'uq_retailers_code' => ['code', 'That retailer code is already in use.'],
            'uq_exec_code' => ['employeeCode', 'That employee code is already in use.'],
            'uq_users_tenant_email' => ['email', 'That email address already has an account.'],
            'uq_users_tenant_phone' => ['phone', 'That mobile number already has an account.'],
            'uq_areas_code' => ['code', 'That area code is already in use.'],
            'uq_routes_code' => ['code', 'That beat code is already in use.'],
            'uq_brands_code' => ['code', 'That brand code is already in use.'],
            'uq_categories_code' => ['code', 'That category code is already in use.'],
            'uq_units_code' => ['code', 'That unit code is already in use.'],
            'uq_offers_code' => ['code', 'That offer code is already in use.'],
            'uq_price_lists_code' => ['code', 'That price list code is already in use.'],
        ];

        $field = 'value';
        $text = 'That value is already in use.';

        if (preg_match('/for key \'(?:[^.\']+\.)?([a-z0-9_]+)\'/i', $message, $m) === 1) {
            if (isset($known[$m[1]])) {
                [$field, $text] = $known[$m[1]];
            } else {
                // Fall back to the last segment of the index name, which is the
                // column in every index this schema declares.
                $parts = explode('_', $m[1]);
                $field = end($parts) ?: 'value';
                $text = 'That ' . str_replace('_', ' ', $field) . ' is already in use.';
            }
        }

        Response::error('DUPLICATE_ENTRY', $text, 409, [$field => [$text]]);
    }

    // 1452: a foreign key points at something that does not exist.
    if (str_contains($message, '1452')) {
        Response::error('FOREIGN_KEY_VIOLATION', 'A related record is missing.', 409);
    }

    // 1451: still referenced elsewhere.
    if (str_contains($message, '1451')) {
        Response::error('RELATION_VIOLATION', 'This record is referenced elsewhere and cannot be removed.', 409);
    }

    error_log('[PDOException] ' . $message);

    Response::error(
        'DATABASE_ERROR',
        Config::isProduction() ? 'A database error occurred.' : $message,
        500
    );
} catch (\Throwable $e) {
    error_log(sprintf('[%s] %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));

    Response::error(
        'INTERNAL_ERROR',
        Config::isProduction()
            ? 'Something went wrong on our side. The issue has been logged.'
            : $e->getMessage(),
        500
    );
}
