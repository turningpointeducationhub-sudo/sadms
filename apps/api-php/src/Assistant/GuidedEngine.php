<?php declare(strict_types=1);

namespace App\Assistant;

use App\Core\Auth;
use App\Support\Clock;

/**
 * P22 — SADMS Help Assistant engine. Guided help, NOT generative AI:
 *   - button-first: role menus, record pickers and follow-up buttons, each an {intent, params} action;
 *   - typed text is matched with reviewed rules (Intents + guide keywords) and runs the SAME actions;
 *   - every live figure comes from Tools (read-only, role/tenant-scoped, existing service calculations);
 *   - answers are fixed EN/HI/MR templates (Phrases) or verified guide articles — nothing is invented;
 *   - when several intents, shops or orders match, the user chooses; nothing is guessed.
 * A reply is "live" only if a Tools lookup actually ran (sources carry the check time).
 */
final class GuidedEngine
{
    /** Quick actions per role: [intent, params, phrase key]. Only topics the role's screens support. */
    public const MENUS = [
        'SUPER_ADMIN' => [
            ['find_order', [], 'm_find_order'], ['retailer_balance', [], 'm_retailer_balance'], ['pending_orders', [], 'm_pending_orders'],
            ['order_blocked', [], 'm_order_blocked'], ['ca_export', [], 'm_ca_export'], ['upi_help', [], 'm_upi_help'], ['today_summary', [], 'm_today_summary'],
        ],
        'SALES_EXECUTIVE' => [
            ['my_orders', [], 'm_my_orders'], ['pending_orders', [], 'm_my_pending'], ['retailer_balance', [], 'm_my_balances'],
            ['order_blocked', [], 'm_my_order_blocked'], ['sales_help', [], 'm_sales_help'],
        ],
        'DRIVER' => [
            ['my_trips', [], 'm_my_trips'], ['remaining_deliveries', [], 'm_remaining'], ['help', ['topic' => 'full_delivery'], null],
            ['help', ['topic' => 'partial_delivery'], null], ['help', ['topic' => 'cancel_delivery'], null], ['payment_help', [], 'm_payment_help'],
            ['help', ['topic' => 'returns_reconciliation'], null],
        ],
    ];

    /** Every intent a role may run (buttons, typed text and history re-checks are all validated against this). */
    public const ROLE_INTENTS = [
        'SUPER_ADMIN' => ['menu', 'topics', 'help', 'find_order', 'order_detail', 'collectible', 'retailer_balance', 'shop_menu', 'pending_orders', 'my_orders',
            'order_blocked', 'placement_check', 'ca_export', 'upi_help', 'today_summary'],
        'SALES_EXECUTIVE' => ['menu', 'topics', 'help', 'find_order', 'order_detail', 'collectible', 'retailer_balance', 'shop_menu', 'pending_orders', 'my_orders',
            'order_blocked', 'placement_check', 'upi_help', 'today_summary', 'sales_help'],
        'DRIVER' => ['menu', 'topics', 'help', 'find_order', 'order_detail', 'collectible', 'my_trips', 'remaining_deliveries', 'upi_help', 'payment_help', 'today_summary'],
    ];

    private const SALES_TOPICS = ['place_order', 'order_status', 'office_payment', 'pending_cheque', 'returns_reconciliation', 'credit_note', 'retailer_balance', 'attendance'];
    private const ORDER_REF = '#\b([A-Z]{1,6}/\d{4}-\d{2}/\d{1,8})\b#i';

    private string $role;
    /** The last action actually run — stored with live answers so history can offer a fresh, re-permissioned "Check again". */
    public ?array $lastAction = null;

    public function __construct(private readonly Tools $tools, private readonly string $lang, private readonly ?array $context)
    {
        $this->role = Auth::role();
    }

    // ============================================================================================ entry points

    /** A button / history action. Unknown or not-permitted intents get the menu, never an error page. */
    public function action(string $intent, array $params): array
    {
        $this->lastAction = ['intent' => $intent, 'params' => $params];
        if (!in_array($intent, self::ROLE_INTENTS[$this->role] ?? [], true)) {
            return $this->reply(Phrases::t('TOOL_NOT_AVAILABLE', $this->lang) . "\n" . Phrases::t('p_menu', $this->lang), $this->menuOptions());
        }

        return match ($intent) {
            'menu' => $this->reply(Phrases::t('p_menu', $this->lang), $this->menuOptions()),
            'topics' => $this->topicsMenu(),
            'help' => $this->help((string) ($params['topic'] ?? '')),
            'find_order' => $this->findOrder($params['next'] ?? 'order_detail'),
            'order_detail' => $this->orderDetail($params['orderRef'] ?? null, ($params['mode'] ?? '') === 'blocked'),
            'collectible' => $this->collectible($params['orderRef'] ?? null),
            'retailer_balance' => $this->retailerBalance($params['retailer'] ?? null),
            'shop_menu' => $this->shopMenu((string) ($params['retailer'] ?? '')),
            'pending_orders' => $this->orderList('OPEN'),
            'my_orders' => $this->orderList(null),
            'order_blocked' => $this->orderBlocked(),
            'placement_check' => $this->placement($params['retailer'] ?? null, $params['amount'] ?? null),
            'ca_export' => $this->caExport($params['period'] ?? null, $params['from'] ?? null, $params['to'] ?? null),
            'upi_help' => $this->upi(),
            'today_summary' => $this->summary(),
            'sales_help' => $this->subMenu('p_sales_help', self::SALES_TOPICS),
            'payment_help' => $this->paymentHelp(),
            'my_trips' => $this->trips(),
            'remaining_deliveries' => $this->remaining(),
        };
    }

    /**
     * Typed text. `$pending` = the value the previous step asked for ({intent, param}), e.g. a shop name after
     * "type its name". A clear new question still wins over the pending prompt.
     */
    public function text(string $message, ?array $pending): array
    {
        $ref = self::orderRef($message);
        $candidates = Intents::match(preg_replace(self::ORDER_REF, ' ', $message) ?? $message, $this->role);
        if ($ref !== null) {
            // An order number was typed: a question about that order beats general help topics.
            $orderish = array_values(array_filter($candidates, static fn (array $c): bool => $c['needs'] === 'order' || $c['intent'] === 'order_blocked'));
            $candidates = $orderish !== [] ? $orderish : array_values(array_filter($candidates, static fn (array $c): bool => !str_starts_with($c['intent'], 'help:')));
        }
        $top = $candidates[0] ?? null;

        if ($pending !== null && ($top === null || $top['intent'] === 'menu' || $top['score'] < 3)) {
            $value = trim($message);
            return match ($pending['param']) {
                'orderRef' => $this->action($pending['intent'], ['orderRef' => $ref ?? $value]),
                'retailer' => $this->action($pending['intent'], ['retailer' => $value]),
                default => $this->unsupported(),
            };
        }

        if ($top === null) {
            if ($ref !== null) {
                return $this->action('order_detail', ['orderRef' => $ref]);
            }
            $shop = $this->tools->retailerFromText($message);
            if ($shop !== null) {
                return isset($shop['clarify']) ? $this->shopChoices('shop_menu', $this->tools->clarify) : $this->action('shop_menu', ['retailer' => $shop['code']]);
            }

            return $this->unsupported();
        }

        // Several different intents equally likely → ask, never guess.
        $tied = array_values(array_filter($candidates, static fn (array $c): bool => $c['score'] === $top['score'] && $c['priority'] === $top['priority']));
        if (count($tied) > 1) {
            $opts = [];
            foreach (array_slice($tied, 0, 4) as $c) {
                $opt = $this->intentOption($c['intent'], $ref);
                if ($opt !== null) {
                    $opts[] = $opt;
                }
            }
            if (count($opts) > 1) {
                return $this->reply(Phrases::t('clarify_intent', $this->lang), $opts);
            }
        }

        return $this->runTyped($top['intent'], $message, $ref);
    }

    // ============================================================================================ typed routing

    private function runTyped(string $intent, string $message, ?string $ref): array
    {
        if (str_starts_with($intent, 'help:')) {
            return $this->action('help', ['topic' => substr($intent, 5)]);
        }
        $orderRef = $ref ?? (($this->context['type'] ?? null) === 'order' ? 'current' : null);
        $saysThisOrder = preg_match('/this order|is order|ya order|या ऑर्डर|इस ऑर्डर/iu', $message) === 1;

        switch ($intent) {
            case 'order_detail':
            case 'collectible':
                return $orderRef === null || ($saysThisOrder && $ref === null && $orderRef !== 'current')
                    ? $this->action('find_order', ['next' => $intent]) : $this->action($intent, ['orderRef' => $orderRef]);
            case 'retailer_balance':
            case 'order_blocked':
                if ($intent === 'order_blocked' && $orderRef !== null) {
                    return $this->action('order_detail', ['orderRef' => $orderRef, 'mode' => 'blocked']);
                }
                $shop = $this->tools->retailerFromText($message);
                $target = $intent === 'retailer_balance' ? 'retailer_balance' : 'placement_check';
                if ($shop !== null && isset($shop['clarify'])) {
                    return $this->shopChoices($target, $this->tools->clarify);
                }
                if ($shop !== null) {
                    $params = ['retailer' => $shop['code']];
                    if ($target === 'placement_check' && preg_match('/(?:₹|rs\.?|rupees?)\s*([\d,]+(?:\.\d{1,2})?)/iu', $message, $am) === 1) {
                        $params['amount'] = str_replace(',', '', $am[1]); // the planned order value the user typed
                    }
                    return $this->action($target, $params);
                }
                return $this->action($intent, []);
            case 'ca_export':
                preg_match_all('/\b(\d{4}-\d{2}-\d{2})\b/', $message, $d);
                if (count($d[1]) >= 1) {
                    return $this->action('ca_export', ['from' => $d[1][0], 'to' => $d[1][1] ?? $d[1][0]]);
                }
                if (preg_match('/last month|pichhle mahine|पिछले महीने|मागच्या महिन्या|गेल्या महिन्या/iu', $message) === 1) {
                    return $this->action('ca_export', ['period' => 'last_month']);
                }
                if (preg_match('/this month|is mahine|इस महीने|या महिन्या/iu', $message) === 1) {
                    return $this->action('ca_export', ['period' => 'this_month']);
                }
                return $this->action('ca_export', []);
            default:
                return $this->action($intent, []);
        }
    }

    private function intentOption(string $intent, ?string $ref): ?array
    {
        if (str_starts_with($intent, 'help:')) {
            $a = Knowledge::article(substr($intent, 5), $this->role);
            return $a === null ? null : $this->opt($a['title'][$this->lang] ?? $a['title']['en'], 'help', ['topic' => $a['id']]);
        }
        $labels = ['collectible' => 'o_order_collect', 'order_detail' => 'm_find_order', 'order_blocked' => 'm_order_blocked', 'retailer_balance' => 'm_retailer_balance',
            'pending_orders' => 'm_pending_orders', 'my_orders' => 'm_my_orders', 'remaining_deliveries' => 'm_remaining', 'my_trips' => 'm_my_trips',
            'today_summary' => 'm_today_summary', 'upi_help' => 'm_upi_help', 'ca_export' => 'm_ca_export', 'payment_help' => 'm_payment_help', 'menu' => 'm_all_topics'];
        if (!isset($labels[$intent]) || !in_array($intent, self::ROLE_INTENTS[$this->role], true)) {
            return null;
        }
        $params = $ref !== null && in_array($intent, ['collectible', 'order_detail'], true) ? ['orderRef' => $ref] : [];

        return $this->opt(Phrases::t($labels[$intent], $this->lang), $intent === 'menu' ? 'topics' : $intent, $params);
    }

    // ============================================================================================ menus & help

    public function menuOptions(): array
    {
        $out = [];
        foreach (self::MENUS[$this->role] ?? [] as [$intent, $params, $key]) {
            if ($key === null) {
                $a = Knowledge::article($params['topic'], $this->role);
                if ($a === null) {
                    continue;
                }
                $out[] = $this->opt($a['title'][$this->lang] ?? $a['title']['en'], $intent, $params);
            } else {
                $out[] = $this->opt(Phrases::t($key, $this->lang), $intent, $params);
            }
        }
        $out[] = $this->opt(Phrases::t('m_all_topics', $this->lang), 'topics', []);

        return $out;
    }

    private function topicsMenu(): array
    {
        $opts = [];
        foreach (Knowledge::doc()['articles'] as $a) {
            if (in_array($this->role, $a['roles'], true)) {
                $opts[] = $this->opt($a['title'][$this->lang] ?? $a['title']['en'], 'help', ['topic' => $a['id']]);
            }
        }

        return $this->reply(Phrases::t('p_topics', $this->lang), $opts);
    }

    private function subMenu(string $promptKey, array $topicIds): array
    {
        $opts = [];
        foreach ($topicIds as $id) {
            $a = Knowledge::article($id, $this->role);
            if ($a !== null) {
                $opts[] = $this->opt($a['title'][$this->lang] ?? $a['title']['en'], 'help', ['topic' => $id]);
            }
        }

        return $this->reply(Phrases::t($promptKey, $this->lang), $opts);
    }

    private function help(string $topic): array
    {
        if ($topic === 'upi_qr') {
            return $this->upi(); // live status is more useful than the static text alone
        }
        $a = $this->tools->guideArticle($topic);
        if ($a === null) {
            return $this->unsupported();
        }
        $opts = [];
        if ($topic === 'payment_at_door' || $topic === 'pending_cheque') {
            $opts[] = $this->opt(Phrases::t('o_due_rule', $this->lang), 'help', ['topic' => 'collectible_amount']);
        }

        return $this->reply($a['body'][$this->lang] ?? $a['body']['en'], $opts);
    }

    private function paymentHelp(): array
    {
        return $this->reply(Phrases::t('p_payment_help', $this->lang), [
            $this->opt(Phrases::t('o_cash', $this->lang), 'help', ['topic' => 'payment_at_door']),
            $this->opt(Phrases::t('o_upi', $this->lang), 'upi_help', []),
            $this->opt(Phrases::t('o_cheque', $this->lang), 'help', ['topic' => 'pending_cheque']),
            $this->opt(Phrases::t('o_balance', $this->lang), 'help', ['topic' => 'payment_at_door']),
        ]);
    }

    private function unsupported(): array
    {
        return $this->reply(Phrases::t('unsupported', $this->lang), $this->menuOptions());
    }

    // ============================================================================================ orders

    private function findOrder(string $next): array
    {
        $next = in_array($next, ['order_detail', 'collectible', 'blocked'], true) ? $next : 'order_detail';
        $intent = $next === 'blocked' ? 'order_detail' : $next;
        $params = $next === 'blocked' ? ['mode' => 'blocked'] : [];
        $opts = [];

        if ($this->role === 'DRIVER') {
            $r = $this->tools->run('get_my_deliveries', ['date' => null]);
            if (isset($r['error'])) {
                return $this->error($r);
            }
            foreach ($r['trips'] as $t) {
                foreach ($t['orders'] as $o) {
                    if (count($opts) < 8 && in_array($t['status'], ['DISPATCHED', 'PLANNED'], true)) {
                        $opts[] = $this->opt($o['orderNumber'] . ' — ' . $o['shop_untrusted'], $intent, $params + ['orderRef' => $o['orderNumber']]);
                    }
                }
            }
            $text = $opts === [] ? Phrases::t('remaining_none', $this->lang) : Phrases::t('p_find_order_driver', $this->lang);

            return $this->reply($text, $opts, ['intent' => $intent, 'param' => 'orderRef', 'params' => $params]);
        }

        $r = $this->tools->run('find_orders', ['status' => null, 'from' => null, 'to' => null, 'retailer' => null]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        foreach (array_slice($r['latest'], 0, 6) as $o) {
            $opts[] = $this->opt($o['orderNumber'] . ' — "' . self::statusLabel($o['status']) . '" — ' . $o['retailer_untrusted'], $intent, $params + ['orderRef' => $o['orderNumber']]);
        }
        $text = $r['total'] === 0 ? Phrases::t('no_orders_visible', $this->lang) : Phrases::t('p_find_order', $this->lang);

        return $this->reply($text, $opts, ['intent' => $intent, 'param' => 'orderRef', 'params' => $params]);
    }

    private function orderDetail(mixed $ref, bool $blocked): array
    {
        $r = $this->tools->run('get_order', ['order_ref' => is_string($ref) ? $ref : null]);
        if (isset($r['clarify'])) {
            return $this->orderChoices($blocked ? ['mode' => 'blocked'] : []);
        }
        if (isset($r['error'])) {
            return $this->error($r, ['ref' => is_string($ref) ? $ref : '']);
        }
        $o = $r['order'];
        $L = $this->lang;
        if ($this->role === 'DRIVER') {
            $lines = [Phrases::t('driver_order', $L, ['order' => $o['orderNumber'], 'trip' => $o['trip'], 'status' => self::statusLabel($o['status'])])];
            $this->lastAttemptLine($o['lastDeliveryAttempt'] ?? null, $lines);
            if (is_array($o['lastCollection'] ?? null)) {
                $c = $o['lastCollection'];
                $lines[] = Phrases::t('driver_last_collection', $L, ['method' => $c['method'], 'amount' => Phrases::inr($c['amount']),
                    'state' => Phrases::has('coll_' . $c['status']) ? Phrases::t('coll_' . $c['status'], $L) : $c['status']]);
            }

            return $this->reply(implode("\n", $lines), [$this->opt(Phrases::t('o_order_collect', $L), 'collectible', ['orderRef' => $o['orderNumber']])]);
        }

        $p = $o['payment'];
        $lines = [Phrases::t('order_status', $L, ['order' => $o['orderNumber'], 'status' => self::statusLabel($o['status']), 'billed' => Phrases::inr($p['billed']),
            'received' => Phrases::inr($p['received']), 'outstanding' => Phrases::inr($p['outstanding'])])];
        if ($p['pendingDriverCheques'] > 0) {
            $lines[] = Phrases::t('order_cheque_hold', $L, ['amount' => Phrases::inr($p['pendingDriverCheques'])]);
        }
        $this->lastAttemptLine($o['lastDeliveryAttempt'] ?? null, $lines);

        if ($blocked) {
            if (($o['pendingRateChangeRequests'] ?? 0) > 0 && $o['status'] === 'PENDING') {
                $lines[] = Phrases::t('blk_rate_change', $L);
            }
            $lines[] = Phrases::t('st_' . $o['status'], $L);
            $next = $o['allowedNextStatuses'];
            if ($next !== []) {
                $lines[] = Phrases::t('you_can_move', $L, ['list' => implode(', ', array_map(static fn (string $s): string => '"' . self::statusLabel($s) . '"', $next))]);
            } elseif (!in_array($o['status'], ['DELIVERED', 'CANCELLED', 'REJECTED'], true)) {
                $lines[] = Phrases::t('you_cannot_move', $L);
            }
            if ($this->role === 'SALES_EXECUTIVE' && ($o['hasInvoice'] ?? false) && in_array($o['status'], ['PENDING', 'APPROVED', 'PACKED'], true)) {
                $lines[] = Phrases::t('se_cancel_invoice', $L);
            }
        }
        $opts = [$this->opt(Phrases::t('o_order_collect', $L), 'collectible', ['orderRef' => $o['orderNumber']])];
        if (!$blocked) {
            $opts[] = $this->opt(Phrases::t('o_order_blocked', $L), 'order_detail', ['orderRef' => $o['orderNumber'], 'mode' => 'blocked']);
        }

        return $this->reply(implode("\n", $lines), $opts);
    }

    private function collectible(mixed $ref): array
    {
        if (!is_string($ref) || $ref === '') {
            return $this->findOrder('collectible');
        }
        $r = $this->tools->run('explain_collectible', ['order_ref' => $ref]);
        if (isset($r['clarify'])) {
            return $this->orderChoices([], 'collectible');
        }
        if (isset($r['error'])) {
            return $this->error($r, ['ref' => $ref]);
        }
        $L = $this->lang;
        if ($this->role === 'DRIVER') {
            if (($r['collectibleNow'] ?? null) === null) {
                $key = ($r['reason'] ?? '') === 'NOTHING_LEFT_THIS_TRIP' ? 'collect_driver_nothing_left' : 'collect_driver_inactive';
                return $this->reply(Phrases::t($key, $L, ['order' => $r['order']]));
            }

            return $this->reply(Phrases::t('collect_driver', $L, ['now' => Phrases::inr($r['collectibleNow']), 'order' => $r['order']]) . "\n"
                . Phrases::t('collect_driver_reason', $L, ['delivered' => Phrases::inr($r['deliveredValueIfFull']), 'retained' => Phrases::inr($r['moneyAlreadyReceived']),
                    'cheques' => Phrases::inr($r['pendingCheques']), 'outstanding' => Phrases::inr($r['invoiceOutstanding'])]),
                [$this->opt(Phrases::t('m_payment_help', $L), 'payment_help', [])]);
        }
        $lines = [Phrases::t('collect_office', $L, ['now' => Phrases::inr($r['officeCanRecordNow']), 'order' => $r['order']])];
        $lines[] = $r['pendingDriverCheques'] > 0
            ? Phrases::t('collect_office_reason_cheque', $L, ['outstanding' => Phrases::inr($r['outstanding']), 'cheque' => Phrases::inr($r['pendingDriverCheques'])])
            : Phrases::t('collect_office_reason', $L, ['billed' => Phrases::inr($r['billed']), 'received' => Phrases::inr($r['received'])]);
        if ($r['officeCanRecordNow'] > 0) {
            $lines[] = Phrases::t('collect_office_next', $L);
        }

        return $this->reply(implode("\n", $lines));
    }

    private function orderList(?string $status): array
    {
        $r = $this->tools->run('find_orders', ['status' => $status, 'from' => null, 'to' => null, 'retailer' => null]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $L = $this->lang;
        $scope = Phrases::t($this->role === 'SALES_EXECUTIVE' ? 'scope_mine' : 'scope_all', $L);
        $what = Phrases::t($status === 'OPEN' ? 'what_open' : 'what_orders', $L);
        if ($r['total'] === 0) {
            return $this->reply(Phrases::t('orders_none', $L, ['what' => $what, 'scope' => $scope, 'range' => '']));
        }
        $breakdown = implode(', ', array_map(static fn ($s, $n): string => '"' . self::statusLabel((string) $s) . '" ' . $n, array_keys($r['byStatus']), $r['byStatus']));
        $lines = [Phrases::t('orders_found', $L, ['count' => $r['total'], 'what' => $what, 'scope' => $scope, 'range' => '', 'breakdown' => $breakdown])];
        $opts = [];
        foreach (array_slice($r['latest'], 0, 6) as $o) {
            $lines[] = '• ' . $o['orderNumber'] . ' — "' . self::statusLabel($o['status']) . '" — ₹' . Phrases::inr($o['total']) . ' — ' . $o['retailer_untrusted'];
            $opts[] = $this->opt($o['orderNumber'], 'order_detail', ['orderRef' => $o['orderNumber']]);
        }

        return $this->reply(implode("\n", $lines), $opts);
    }

    private function orderBlocked(): array
    {
        return $this->reply(Phrases::t('p_blocked_which', $this->lang), [
            $this->opt(Phrases::t('o_blocked_new', $this->lang), 'placement_check', []),
            $this->opt(Phrases::t('o_blocked_existing', $this->lang), 'find_order', ['next' => 'blocked']),
        ]);
    }

    // ============================================================================================ shops

    private function retailerBalance(mixed $retailer): array
    {
        $L = $this->lang;
        if (!is_string($retailer) || trim($retailer) === '') {
            $r = $this->tools->run('retailers_with_balance', []);
            if (isset($r['error'])) {
                return $this->error($r);
            }
            if ($r['shops'] === []) {
                return $this->reply(Phrases::t('balances_none', $L), [], ['intent' => 'retailer_balance', 'param' => 'retailer']);
            }
            $opts = array_map(fn (array $s): array => $this->opt($s['code'] . ' — ' . $s['name_untrusted'] . ' — ₹' . Phrases::inr($s['outstanding']), 'retailer_balance', ['retailer' => $s['code']]), $r['shops']);

            return $this->reply(Phrases::t('balances_list', $L, ['count' => $r['shopsWithBalance']]), $opts, ['intent' => 'retailer_balance', 'param' => 'retailer']);
        }
        $r = $this->tools->run('get_retailer_balance', ['retailer' => $retailer]);
        if (isset($r['clarify'])) {
            return $this->shopChoices('retailer_balance', $r['clarify']);
        }
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $lines = [Phrases::t('retailer_balance', $L, ['shop' => $r['retailer']['name_untrusted'], 'code' => $r['retailer']['code'],
            'total' => Phrases::inr($r['outstandingTotal']), 'count' => $r['openOrderCount']])];
        $opts = [];
        foreach (array_slice($r['openOrders'], 0, 5) as $o) {
            $lines[] = '• ' . $o['orderNumber'] . ' — ₹' . Phrases::inr($o['outstanding']) . ' ("' . self::statusLabel($o['status']) . '")';
            $opts[] = $this->opt($o['orderNumber'], 'order_detail', ['orderRef' => $o['orderNumber']]);
        }
        if ($r['pendingDriverCheques'] > 0) {
            $lines[] = Phrases::t('retailer_cheques', $L, ['amount' => Phrases::inr($r['pendingDriverCheques'])]);
        }
        $lines[] = $r['creditLimit'] > 0
            ? Phrases::t('retailer_credit', $L, ['limit' => Phrases::inr($r['creditLimit']), 'exposure' => Phrases::inr($r['creditExposure']), 'available' => Phrases::inr($r['creditAvailable'])])
            : Phrases::t('retailer_no_limit', $L);
        $opts[] = $this->opt(Phrases::t('o_shop_place', $L), 'placement_check', ['retailer' => $r['retailer']['code']]);

        return $this->reply(implode("\n", $lines), $opts);
    }

    private function shopMenu(string $code): array
    {
        $r = $this->tools->resolveRetailer($code);
        if (isset($r['clarify'])) {
            return $this->shopChoices('shop_menu', $r['clarify']);
        }
        if (isset($r['error'])) {
            return $this->error($r);
        }

        return $this->reply(Phrases::t('shop_what', $this->lang, ['shop' => mb_substr((string) $r['shop_name'], 0, 80), 'code' => $r['code']]), [
            $this->opt(Phrases::t('o_shop_balance', $this->lang), 'retailer_balance', ['retailer' => $r['code']]),
            $this->opt(Phrases::t('o_shop_place', $this->lang), 'placement_check', ['retailer' => $r['code']]),
        ]);
    }

    private function placement(mixed $retailer, mixed $amount = null): array
    {
        $L = $this->lang;
        if (!is_string($retailer) || trim($retailer) === '') {
            $r = $this->tools->run('retailer_picker', []);
            if (isset($r['error'])) {
                return $this->error($r);
            }
            if ($r['shops'] === []) {
                return $this->reply(Phrases::t('shops_none', $L));
            }
            $opts = array_map(fn (array $s): array => $this->opt($s['code'] . ' — ' . $s['name_untrusted'], 'placement_check', ['retailer' => $s['code']]), $r['shops']);

            return $this->reply(Phrases::t('p_pick_shop', $L) . ($r['more'] ? "\n" . Phrases::t('p_pick_shop_more', $L) : ''), $opts,
                ['intent' => 'placement_check', 'param' => 'retailer']);
        }
        $r = $this->tools->run('check_order_placement', ['retailer' => $retailer, 'amount' => is_string($amount) ? $amount : null]);
        if (isset($r['clarify'])) {
            return $this->shopChoices('placement_check', $r['clarify']);
        }
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $shop = $r['retailer']['name_untrusted'];
        $code = $r['retailer']['code'];
        $balance = [$this->opt(Phrases::t('o_shop_balance', $L), 'retailer_balance', ['retailer' => $code])];
        if (in_array('RETAILER_INACTIVE', $r['blockingReasons'], true)) {
            return $this->reply(Phrases::t('place_inactive', $L, ['shop' => $shop, 'code' => $code]), $balance);
        }
        if (in_array('CREDIT_LIMIT', $r['blockingReasons'], true)) {
            $planned = $r['plannedAmount'] !== null ? ', ₹' . Phrases::inr($r['plannedAmount']) . ' ' . ['en' => 'planned', 'hi' => 'नया ऑर्डर', 'mr' => 'नवी ऑर्डर'][$L] : '';

            return $this->reply(Phrases::t('place_blocked_credit', $L, ['limit' => Phrases::inr($r['creditLimit']), 'exposure' => Phrases::inr($r['creditExposure']),
                'room' => Phrases::inr(max(0, (float) $r['roomUnderLimit'])), 'planned' => $planned]) . "\n" . Phrases::t('place_blocked_credit_next', $L), $balance);
        }
        $room = $r['roomUnderLimit'] !== null ? ' (₹' . Phrases::inr($r['roomUnderLimit']) . ' ' . ['en' => 'room under the credit limit', 'hi' => 'क्रेडिट लिमिट में बाकी', 'mr' => 'क्रेडिट मर्यादेत उरले'][$L] . ')' : '';
        $text = Phrases::t('place_ok', $L, ['shop' => $shop, 'code' => $code, 'room' => $room]);
        if ($r['roomUnderLimit'] !== null) {
            $text .= "\n" . Phrases::t('place_room_note', $L, ['room' => Phrases::inr(max(0, (float) $r['roomUnderLimit'])), 'limit' => Phrases::inr($r['creditLimit']), 'exposure' => Phrases::inr($r['creditExposure'])]);
        }

        return $this->reply($text, $balance);
    }

    // ============================================================================================ other live topics

    private function upi(): array
    {
        $r = $this->tools->run('get_upi_status', []);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $L = $this->lang;
        $text = $r['configured']
            ? Phrases::t('upi_ok', $L, ['payee' => $r['payeeName']])
            : Phrases::t($this->role === 'SUPER_ADMIN' ? 'upi_missing_admin' : 'upi_missing_staff', $L);

        return $this->reply($text . "\n" . Phrases::t('upi_qr_not_payment', $L));
    }

    private function caExport(mixed $period, mixed $from, mixed $to): array
    {
        $L = $this->lang;
        if ($period === 'this_month') {
            $from = Clock::monthStart();
            $to = Clock::businessDate();
        } elseif ($period === 'last_month') {
            $from = Clock::monthStart('first day of last month');
            $to = Clock::monthEnd('first day of last month');
        }
        if (!is_string($from) || !is_string($to)) {
            return $this->reply(Phrases::t('p_ca_period', $L), [
                $this->opt(Phrases::t('o_this_month', $L), 'ca_export', ['period' => 'this_month']),
                $this->opt(Phrases::t('o_last_month', $L), 'ca_export', ['period' => 'last_month']),
                $this->opt(Phrases::t('o_how_export', $L), 'help', ['topic' => 'ca_export']),
            ]);
        }
        $r = $this->tools->run('check_ca_export', ['from' => $from, 'to' => $to]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $s = $r['summary'];
        $lines = [Phrases::t('ca_summary', $L, ['range' => $r['range'], 'invoices' => $s['invoiceCount'], 'blocked' => $s['blockedInvoiceCount'],
            'errors' => $s['errorCount'], 'warnings' => $s['warningCount']])];
        foreach (array_slice($r['issues'], 0, 5) as $i) {
            $lines[] = '• ' . strtoupper($i['severity']) . ' ' . $i['code'] . ' ×' . $i['count'] . ($i['invoices'] ? ' (' . implode(', ', $i['invoices']) . ')' : '') . ' — ' . $i['example'];
        }
        $lines[] = Phrases::t($s['blockedInvoiceCount'] > 0 ? 'ca_next_blocked' : 'ca_next_ok', $L);

        return $this->reply(implode("\n", $lines), [$this->opt(Phrases::t('o_how_export', $L), 'help', ['topic' => 'ca_export'])]);
    }

    private function summary(): array
    {
        $r = $this->tools->run('summarize_activity', ['from' => null, 'to' => null]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $L = $this->lang;
        $list = static fn (array $kv): string => $kv === [] ? Phrases::t('none', $L) : implode(', ', array_map(static fn ($k, $v): string => $k . ' ' . $v, array_keys($kv), $kv));
        if ($this->role === 'DRIVER') {
            $coll = $r['collectionsByMethod'] === [] ? Phrases::t('none', $L)
                : implode(', ', array_map(static fn (array $c): string => $c['method'] . ' ' . $c['count'] . ' (₹' . Phrases::inr($c['total']) . ')', $r['collectionsByMethod']));

            return $this->reply(Phrases::t('summary_driver', $L, ['range' => $r['range'], 'list' => $list($r['attemptsByOutcome']), 'coll' => $coll]));
        }
        $orders = array_sum(array_column($r['ordersCreatedByStatus'], 'count'));
        $value = array_sum(array_column($r['ordersCreatedByStatus'], 'value'));
        $scope = Phrases::t($this->role === 'SALES_EXECUTIVE' ? 'scope_mine' : 'scope_all', $L);

        return $this->reply(Phrases::t('summary_head', $L, ['range' => $r['range'], 'scope' => $scope, 'orders' => $orders, 'value' => Phrases::inr($value),
            'payments' => $r['paymentsRecorded']['count'], 'paid' => Phrases::inr($r['paymentsRecorded']['total'])]) . "\n"
            . Phrases::t('summary_attempts', $L, ['list' => $list($r['deliveryAttemptsByOutcome'])]));
    }

    private function trips(): array
    {
        $r = $this->tools->run('get_my_deliveries', ['date' => null]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        if ($r['trips'] === []) {
            return $this->reply(Phrases::t('trips_none', $this->lang));
        }
        $lines = [];
        foreach ($r['trips'] as $t) {
            $c = $t['counts'];
            $lines[] = Phrases::t('trips', $this->lang, ['trip' => $t['planNumber'], 'date' => $t['planDate'], 'todo' => $c['toDeliver'], 'done' => $c['delivered'],
                'partial' => $c['partlyDelivered'], 'cancelled' => $c['cancelledAttempt']]);
        }

        return $this->reply(implode("\n", $lines), [$this->opt(Phrases::t('m_remaining', $this->lang), 'remaining_deliveries', [])]);
    }

    private function remaining(): array
    {
        $r = $this->tools->run('get_my_deliveries', ['date' => null]);
        if (isset($r['error'])) {
            return $this->error($r);
        }
        $todo = [];
        foreach ($r['trips'] as $t) {
            foreach ($t['orders'] as $o) {
                if ($o['state'] === 'toDeliver') {
                    $todo[] = $o + ['trip' => $t['planNumber']];
                }
            }
        }
        if ($todo === []) {
            return $this->reply(Phrases::t('remaining_none', $this->lang));
        }
        $lines = [Phrases::t('remaining_head', $this->lang, ['count' => count($todo)])];
        $opts = [];
        foreach (array_slice($todo, 0, 10) as $o) {
            $lines[] = '• ' . $o['orderNumber'] . ' — ' . $o['shop_untrusted'] . ' (' . $o['trip'] . ')';
            if (count($opts) < 6) {
                $opts[] = $this->opt($o['orderNumber'] . ' — ' . Phrases::t('o_order_collect', $this->lang), 'collectible', ['orderRef' => $o['orderNumber']]);
            }
        }
        $lines[] = Phrases::t('next_open_trip', $this->lang);

        return $this->reply(implode("\n", $lines), $opts);
    }

    // ============================================================================================ helpers

    private function shopChoices(string $intent, ?array $clarify): array
    {
        $opts = [];
        foreach (($clarify['options'] ?? []) as $label) {
            $code = explode(' — ', $label)[0];
            $opts[] = $this->opt($label, $intent, ['retailer' => $code]);
        }

        return $this->reply(Phrases::t('clarify_retailer', $this->lang), $opts);
    }

    private function orderChoices(array $params, string $intent = 'order_detail'): array
    {
        $opts = [];
        foreach (($this->tools->clarify['options'] ?? []) as $num) {
            $opts[] = $this->opt($num, $intent, $params + ['orderRef' => $num]);
        }

        return $this->reply(Phrases::t('clarify_order', $this->lang), $opts);
    }

    private function lastAttemptLine(?array $a, array &$lines): void
    {
        if (is_array($a) && $a['outcome'] !== null) {
            $lines[] = Phrases::t('order_last_attempt', $this->lang, ['outcome' => $a['outcome'], 'at' => self::istTime((string) $a['at'])]);
        }
    }

    private function error(array $r, array $vars = []): array
    {
        $code = (string) ($r['error'] ?? 'CHECK_FAILED');
        if ($code === 'NOT_AVAILABLE') {
            return $this->reply((string) $r['message'], $this->menuOptions());
        }

        return $this->reply(Phrases::has($code) ? Phrases::t($code, $this->lang, $vars) : Phrases::t('CHECK_FAILED', $this->lang),
            $code === 'CHECK_FAILED' ? [] : $this->menuOptions(), null, $code === 'CHECK_FAILED');
    }

    private function opt(string $label, string $intent, array $params): array
    {
        return ['label' => mb_substr($label, 0, 120), 'action' => ['intent' => $intent, 'params' => $params]];
    }

    /** @param ?array{intent:string,param:string,params?:array} $expect what a typed reply to this step means */
    private function reply(string $text, array $options = [], ?array $expect = null, bool $failed = false): array
    {
        return [
            'text' => $text,
            'options' => $options,
            'expect' => $expect,
            'live' => $this->tools->sources !== [],
            'failed' => $failed,
            'sources' => $this->tools->sources,
            'topics' => array_values(array_filter(array_map(function (string $id): ?array {
                $a = Knowledge::article($id, $this->role);
                return $a === null ? null : ['id' => $id, 'title' => $a['title'][$this->lang] ?? $a['title']['en']];
            }, $this->tools->topics))),
            'actions' => $this->tools->actions,
        ];
    }

    public static function orderRef(string $message): ?string
    {
        if (preg_match(self::ORDER_REF, $message, $m) === 1) {
            return strtoupper($m[1]);
        }
        if (preg_match('/(?:order|ऑर्डर)\s*(?:no\.?|number|नंबर|क्र\.?)?\s*#?\s*(\d{1,6})\b|#(\d{1,6})\b/iu', $message, $m) === 1) {
            return ($m[1] ?? '') !== '' ? $m[1] : $m[2];
        }

        return null;
    }

    public static function statusLabel(string $s): string
    {
        return ['PENDING' => 'Pending', 'APPROVED' => 'Approved', 'PACKED' => 'Packed', 'DISPATCHED' => 'Dispatched', 'OUT_FOR_DELIVERY' => 'Out for Delivery',
            'DELIVERED' => 'Delivered', 'CANCELLED' => 'Cancelled', 'REJECTED' => 'Rejected'][$s] ?? $s;
    }

    private static function istTime(string $utc): string
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('d M Y, h:i A');
        } catch (\Throwable) {
            return $utc;
        }
    }
}
