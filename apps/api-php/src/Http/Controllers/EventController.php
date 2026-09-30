<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;

/**
 * Server-Sent Events, adapted for shared hosting.
 *
 * The Node version held this connection open for hours. Shared hosting will
 * not allow that: PHP has a max_execution_time, Apache workers are finite, and
 * a proxy cuts an idle connection after 30-60 seconds. Holding one open per
 * signed-in user would exhaust the worker pool long before it exhausted
 * anyone's patience.
 *
 * So the stream is deliberately SHORT — it reports anything new, heartbeats
 * for a few seconds, then closes cleanly. The client's existing reconnect loop
 * turns that into polling without the frontend needing to know. Updates arrive
 * within about twenty seconds rather than instantly, which is the honest cost
 * of this hosting.
 */
final class EventController
{
    /** Below the usual 30s proxy timeout, and well below max_execution_time. */
    private const LIFETIME_SECONDS = 20;
    private const TICK_SECONDS = 4;

    public function stream(Request $request): never
    {
        // Sessions lock: without closing it, this request blocks every other
        // request from the same browser for its whole lifetime.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        @set_time_limit(self::LIFETIME_SECONDS + 10);
        ignore_user_abort(false);

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        // Tells nginx and most shared-host proxies not to buffer this.
        header('X-Accel-Buffering: no');

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $this->send('connected', ['userId' => Auth::id()]);

        $since = date('Y-m-d H:i:s', time() - 60);
        $deadline = time() + self::LIFETIME_SECONDS;

        while (time() < $deadline) {
            if (connection_aborted() === 1) {
                break;
            }

            // Only this user's notifications: the scoping that the REST
            // endpoints apply must not be bypassed by the live channel. An
            // unaddressed broadcast is how one retailer ends up watching
            // another retailer's orders move.
            $rows = Database::select(
                'SELECT id, type, title, message, link_url, created_at
                   FROM notifications
                  WHERE user_id = :u AND created_at > :since
                  ORDER BY created_at ASC LIMIT 20',
                ['u' => Auth::id(), 'since' => $since]
            );

            foreach ($rows as $row) {
                $this->send(
                    str_starts_with($row['type'], 'ORDER_') ? 'order.status_changed' : 'notification.created',
                    ['id' => $row['id'], 'title' => $row['title'], 'message' => $row['message'],
                     'linkUrl' => $row['link_url']]
                );

                $since = $row['created_at'];
            }

            $this->send('heartbeat', ['t' => time()]);

            sleep(self::TICK_SECONDS);
        }

        exit;
    }

    private function send(string $event, array $payload): void
    {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($payload) . "\n\n";

        flush();
    }
}
