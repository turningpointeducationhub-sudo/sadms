<?php declare(strict_types=1);

namespace App\Assistant;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * P22 — SADMS Help Assistant orchestration (guided help; no AI, no external calls). Writes ONLY the assistant_* tables
 * (preferences, conversations, messages, usage counts); every business read goes through Tools.
 *
 *   identity    user / role / tenant from Auth on EVERY request (public_html/index.php re-checks the token, the user's
 *               ACTIVE status and the single-device session each time); a conversation is loaded only WHERE id AND
 *               tenant_id AND user_id match — anyone else gets 404.
 *   actions     button actions are validated here (intent allowed for the role, parameters whitelisted) and then run
 *               through the same scoped Tools as typed questions.
 *   history     live answers are NOT stored: history shows "live answer from <time> — check again", and checking again
 *               re-runs the action under the user's CURRENT permissions. Removed access never leaks through history.
 *   context     the screen sends only a route (+ an order id on the driver delivery screen); the server re-resolves the
 *               record inside the caller's scope and drops it if it is not visible.
 *   logging     error_log gets codes only — never questions, answers or business records.
 */
final class AssistantService
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public static function bootstrap(mixed $lang): array
    {
        $saved = self::savedLanguage();
        $l = Language::normalize($lang) ?? $saved ?? 'en';
        $engine = new GuidedEngine(new Tools(null), $l, null);

        return [
            'enabled' => AssistantConfig::enabled(),
            'language' => $saved,                 // null = not chosen yet
            'languages' => Language::SUPPORTED,
            'menu' => $engine->menuOptions(),     // labels in $l
            'menuLanguage' => $l,
            'maxInputChars' => AssistantConfig::maxInputChars(),
            'guideVersion' => Knowledge::version(),
            'businessDate' => Clock::businessDate(),
        ];
    }

    public static function savedLanguage(): ?string
    {
        $v = Database::scalar('SELECT language FROM assistant_preferences WHERE user_id = :u AND tenant_id = :t', ['u' => Auth::id(), 't' => Auth::tenantId()]);

        return Language::normalize($v);
    }

    public static function setLanguage(mixed $lang): array
    {
        $l = Language::normalize($lang);
        if ($l === null) {
            throw HttpException::validation(['language' => ['Choose en, hi or mr.']]);
        }
        Database::run(
            'INSERT INTO assistant_preferences (user_id, tenant_id, language, updated_at) VALUES (:u, :t, :l, :n)
             ON DUPLICATE KEY UPDATE language = VALUES(language), updated_at = VALUES(updated_at)',
            ['u' => Auth::id(), 't' => Auth::tenantId(), 'l' => $l, 'n' => Clock::utc()]
        );

        return ['language' => $l];
    }

    public static function listConversations(): array
    {
        return array_map(static fn (array $r): array => ['id' => $r['id'], 'title' => $r['title'], 'language' => $r['language'], 'updatedAt' => $r['updated_at']],
            Database::select('SELECT id, title, language, updated_at FROM assistant_conversations WHERE tenant_id = :t AND user_id = :u ORDER BY updated_at DESC LIMIT 20',
                ['t' => Auth::tenantId(), 'u' => Auth::id()]));
    }

    public static function conversation(string $id): array
    {
        $c = self::ownConversation($id);
        $msgs = Database::select('SELECT id, role, content, meta, created_at FROM assistant_messages WHERE conversation_id = :c AND tenant_id = :t AND user_id = :u ORDER BY created_at ASC, id ASC LIMIT 200',
            ['c' => $c['id'], 't' => Auth::tenantId(), 'u' => Auth::id()]);

        return ['id' => $c['id'], 'title' => $c['title'], 'language' => $c['language'],
            'messages' => array_map(static fn (array $m): array => self::presentStored($m, $c['language']), $msgs)];
    }

    public static function deleteConversation(string $id): void
    {
        $c = self::ownConversation($id);
        Database::run('DELETE FROM assistant_messages WHERE conversation_id = :c AND tenant_id = :t AND user_id = :u', ['c' => $c['id'], 't' => Auth::tenantId(), 'u' => Auth::id()]);
        Database::run('DELETE FROM assistant_conversations WHERE id = :c AND tenant_id = :t AND user_id = :u', ['c' => $c['id'], 't' => Auth::tenantId(), 'u' => Auth::id()]);
    }

    /**
     * @param array{conversationId?:mixed,message?:mixed,action?:mixed,label?:mixed,expect?:mixed,language?:mixed,context?:mixed} $in
     */
    public static function ask(array $in): array
    {
        $started = microtime(true);
        $role = Auth::role();
        $action = self::validAction($in['action'] ?? null, $role);
        $message = is_string($in['message'] ?? null) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $in['message']) ?? '') : '';
        if ($action === null && $message === '') {
            throw HttpException::validation(['message' => ['Type a question or choose a topic.']]);
        }
        $lang = Language::normalize($in['language'] ?? null) ?? self::savedLanguage() ?? ($message !== '' ? Language::detect($message) : 'en');
        if (mb_strlen($message) > AssistantConfig::maxInputChars()) {
            $msg = Phrases::t('too_long', $lang, ['max' => AssistantConfig::maxInputChars()]);
            throw HttpException::validation(['message' => [$msg]], $msg);
        }

        $conv = null;
        $convId = $in['conversationId'] ?? null;
        if ($convId !== null && $convId !== '') {
            $conv = self::ownConversation(is_string($convId) ? $convId : '');
        }
        if (!AssistantConfig::enabled()) {
            return self::notice($conv, $lang, Phrases::t('off', $lang), 'off');
        }
        $limit = self::limitReached();
        if ($limit !== null) {
            self::meter(null, null, 0, $limit, $started);

            return self::notice($conv, $lang, Phrases::t($limit, $lang), $limit);
        }

        [$context, $contextDropped] = self::validateContext($in['context'] ?? null);
        $userText = $action !== null ? self::label($in['label'] ?? null, $action['intent']) : $message;
        if ($conv === null) {
            $conv = ['id' => Uuid::v4(), 'title' => mb_substr($userText, 0, 60)];
            Database::insert('assistant_conversations', ['id' => $conv['id'], 'tenant_id' => Auth::tenantId(), 'user_id' => Auth::id(),
                'language' => $lang, 'title' => $conv['title'], 'created_at' => Clock::utc(), 'updated_at' => Clock::utc()]);
        }
        $userMsgId = self::store($conv['id'], 'user', $userText, ['language' => $lang, 'kind' => $action !== null ? 'button' : 'text']);

        $tools = new Tools($context);
        $engine = new GuidedEngine($tools, $lang, $context);
        $reply = $action !== null ? $engine->action($action['intent'], $action['params']) : $engine->text($message, self::validExpect($in['expect'] ?? null, $role));
        if ($contextDropped) {
            $reply['text'] = Phrases::t('context_dropped', $lang) . "\n" . $reply['text'];
        }
        $reply['language'] = $lang;
        $reply['context'] = $context['label'] ?? null;
        $reply['checkedAt'] = $reply['live'] ? Clock::utc() : null;

        // Live figures are never written to history; only what is needed to check again under current permissions.
        $meta = ['language' => $lang, 'live' => $reply['live'], 'checkedAt' => $reply['checkedAt'], 'failed' => $reply['failed'],
            'recheck' => $reply['live'] ? $engine->lastAction : null,
            'topics' => $reply['topics'], 'options' => $reply['live'] ? [] : $reply['options'], 'actions' => $reply['live'] ? [] : $reply['actions']];
        $msgId = self::store($conv['id'], 'assistant', $reply['live'] ? '' : $reply['text'], $meta);
        Database::run('UPDATE assistant_conversations SET updated_at = :n, language = :l WHERE id = :c AND tenant_id = :t AND user_id = :u',
            ['n' => Clock::utc(), 'l' => $lang, 'c' => $conv['id'], 't' => Auth::tenantId(), 'u' => Auth::id()]);
        self::meter($conv['id'], $engine->lastAction['intent'] ?? 'text', $tools->calls, $reply['failed'] ? 'check_failed' : 'ok', $started);

        return ['conversationId' => $conv['id'], 'language' => $lang, 'userMessageId' => $userMsgId,
            'message' => ['id' => $msgId, 'role' => 'assistant', 'createdAt' => Clock::utc()] + $reply];
    }

    // --------------------------------------------------------------------------------------------- validation

    /** @return ?array{intent:string,params:array<string,string>} */
    public static function validAction(mixed $raw, string $role): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $intent = $raw['intent'] ?? null;
        if (!is_string($intent) || !in_array($intent, GuidedEngine::ROLE_INTENTS[$role] ?? [], true)) {
            throw HttpException::validation(['action' => ['That help topic is not available for your role.']]);
        }
        $rules = [
            'orderRef' => '#^(current|\d{1,6}|[A-Za-z]{1,6}/\d{4}-\d{2}/\d{1,8})$#',
            'retailer' => '/^[\p{L}\p{M}\p{N} .,&\'()\/-]{2,60}$/u',
            'period' => '/^(this_month|last_month)$/',
            'from' => '/^\d{4}-\d{2}-\d{2}$/',
            'to' => '/^\d{4}-\d{2}-\d{2}$/',
            'topic' => '/^[a-z_]{2,40}$/',
            'mode' => '/^blocked$/',
            'next' => '/^(order_detail|collectible|blocked)$/',
            'amount' => '/^\d{1,9}(\.\d{1,2})?$/',
        ];
        $params = [];
        foreach ((array) ($raw['params'] ?? []) as $k => $v) {
            if (!isset($rules[$k]) || !is_string($v) || preg_match($rules[$k], $v) !== 1) {
                throw HttpException::validation(['action' => ['Invalid choice.']]);
            }
            $params[$k] = $v;
        }

        return ['intent' => $intent, 'params' => $params];
    }

    /** @return ?array{intent:string,param:string} */
    private static function validExpect(mixed $raw, string $role): ?array
    {
        if (!is_array($raw) || !is_string($raw['intent'] ?? null) || !is_string($raw['param'] ?? null)) {
            return null;
        }
        if (!in_array($raw['intent'], GuidedEngine::ROLE_INTENTS[$role] ?? [], true) || !in_array($raw['param'], ['orderRef', 'retailer'], true)) {
            return null;
        }

        return ['intent' => $raw['intent'], 'param' => $raw['param']];
    }

    private static function label(mixed $label, string $intent): string
    {
        $l = is_string($label) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $label) ?? '') : '';

        return $l !== '' ? mb_substr($l, 0, 120) : $intent;
    }

    /**
     * @return array{0:?array{type:string,label:string,orderNumber?:string,route:string},1:bool}
     */
    public static function validateContext(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [null, false];
        }
        $route = is_string($raw['route'] ?? null) ? $raw['route'] : '';
        if ($route === '' || mb_strlen($route) > 120 || preg_match('#^/[A-Za-z0-9/_-]*$#', $route) !== 1) {
            return [null, false];
        }
        $role = Auth::role();
        $tenantId = Auth::tenantId();

        if (preg_match('#^/orders/(' . self::UUID . ')$#', $route, $m) === 1) {
            if ($role === 'DRIVER') {
                return [null, true];
            }
            [$scopeSql, $scopeParams] = Auth::orderScope('o');
            $o = Database::selectOne("SELECT o.order_number FROM orders o WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL $scopeSql",
                ['id' => $m[1], 't' => $tenantId] + $scopeParams);
            if ($o === null) {
                return [null, true];
            }

            return [['type' => 'order', 'orderNumber' => $o['order_number'], 'route' => '/orders/:id', 'label' => 'Order ' . $o['order_number']], false];
        }
        if (preg_match('#^/my-deliveries/(' . self::UUID . ')$#', $route, $m) === 1) {
            if ($role !== 'DRIVER') {
                return [null, true];
            }
            $p = Database::selectOne('SELECT vp.plan_number FROM vehicle_plans vp WHERE vp.id = :id AND vp.tenant_id = :t AND vp.driver_id = :d AND vp.deleted_at IS NULL',
                ['id' => $m[1], 't' => $tenantId, 'd' => Auth::driverId() ?? '__none__']);
            if ($p === null) {
                return [null, true];
            }
            $orderId = is_string($raw['orderId'] ?? null) && preg_match('#^' . self::UUID . '$#', $raw['orderId']) === 1 ? $raw['orderId'] : null;
            if ($orderId !== null) {
                $o = Database::selectOne(
                    "SELECT o.order_number FROM vehicle_plan_orders vpo JOIN vehicle_plans vp ON vp.id = vpo.vehicle_plan_id JOIN orders o ON o.id = vpo.order_id
                      WHERE vpo.order_id = :o AND vp.id = :p AND vp.tenant_id = :t AND vp.driver_id = :d AND vpo.removed_at IS NULL",
                    ['o' => $orderId, 'p' => $m[1], 't' => $tenantId, 'd' => Auth::driverId() ?? '__none__']);
                if ($o !== null) {
                    return [['type' => 'order', 'orderNumber' => $o['order_number'], 'route' => '/my-deliveries/:id',
                        'label' => 'Order ' . $o['order_number'] . ' · ' . $p['plan_number']], false];
                }
            }

            return [['type' => 'trip', 'planNumber' => $p['plan_number'], 'route' => '/my-deliveries/:id', 'label' => 'Trip ' . $p['plan_number']], false];
        }

        return [null, false];
    }

    // --------------------------------------------------------------------------------------------- internals

    private static function limitReached(): ?string
    {
        $tenantId = Auth::tenantId();
        $ok = "outcome NOT IN ('rate_user','rate_tenant')";
        $userHour = (int) Database::scalar("SELECT COUNT(*) FROM assistant_usage WHERE tenant_id = :t AND user_id = :u AND created_at >= :since AND $ok",
            ['t' => $tenantId, 'u' => Auth::id(), 'since' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ($userHour >= AssistantConfig::ratePerUserHour()) {
            return 'rate_user';
        }
        $dayStart = (new \DateTimeImmutable(Clock::businessDate() . ' 00:00:00', new \DateTimeZone(Clock::BUSINESS_TZ)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $tenantDay = (int) Database::scalar("SELECT COUNT(*) FROM assistant_usage WHERE tenant_id = :t AND created_at >= :since AND $ok", ['t' => $tenantId, 'since' => $dayStart]);

        return $tenantDay >= AssistantConfig::ratePerTenantDay() ? 'rate_tenant' : null;
    }

    private static function meter(?string $convId, ?string $intent, int $lookups, string $outcome, float $started): void
    {
        try {
            Database::insert('assistant_usage', [
                'id' => Uuid::v4(), 'tenant_id' => Auth::tenantId(), 'user_id' => Auth::id(), 'conversation_id' => $convId,
                'intent' => $intent === null ? null : mb_substr($intent, 0, 40), 'lookups' => $lookups, 'outcome' => mb_substr($outcome, 0, 40),
                'latency_ms' => (int) round((microtime(true) - $started) * 1000), 'created_at' => Clock::utc(),
            ]);
        } catch (\Throwable $e) {
            error_log('[assistant] usage not recorded: ' . get_class($e)); // the answer is still returned
        }
    }

    private static function store(string $convId, string $role, string $content, array $meta): string
    {
        $id = Uuid::v4();
        Database::insert('assistant_messages', ['id' => $id, 'conversation_id' => $convId, 'tenant_id' => Auth::tenantId(), 'user_id' => Auth::id(),
            'role' => $role, 'content' => $content, 'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'created_at' => Clock::utc()]);

        return $id;
    }

    /** @return array<string,string> */
    private static function ownConversation(string $id): array
    {
        if (preg_match('#^' . self::UUID . '$#', $id) !== 1) {
            throw HttpException::notFound('Conversation');
        }
        $c = Database::selectOne('SELECT id, title, language FROM assistant_conversations WHERE id = :id AND tenant_id = :t AND user_id = :u',
            ['id' => $id, 't' => Auth::tenantId(), 'u' => Auth::id()]);
        if ($c === null) {
            throw HttpException::notFound('Conversation');
        }

        return $c;
    }

    private static function notice(?array $conv, string $lang, string $text, string $outcome): array
    {
        return [
            'conversationId' => $conv['id'] ?? null,
            'language' => $lang,
            'userMessageId' => null,
            'message' => ['id' => null, 'role' => 'assistant', 'text' => $text, 'options' => [], 'expect' => null, 'live' => false, 'failed' => false,
                'sources' => [], 'topics' => [], 'actions' => [], 'context' => null, 'checkedAt' => null, 'outcome' => $outcome, 'language' => $lang, 'createdAt' => Clock::utc()],
        ];
    }

    /** A stored message as shown in history. Live answers come back as "live answer from <time> — check again". */
    private static function presentStored(array $m, string $convLang): array
    {
        $meta = json_decode((string) ($m['meta'] ?? ''), true) ?: [];
        $lang = Language::normalize($meta['language'] ?? null) ?? Language::normalize($convLang) ?? 'en';
        $base = ['id' => $m['id'], 'role' => $m['role'], 'createdAt' => $m['created_at'], 'language' => $lang, 'live' => false, 'failed' => (bool) ($meta['failed'] ?? false),
            'sources' => [], 'topics' => $meta['topics'] ?? [], 'actions' => $meta['actions'] ?? [], 'options' => $meta['options'] ?? [], 'expect' => null, 'context' => null];
        if ($m['role'] === 'assistant' && ($meta['live'] ?? false)) {
            $re = is_array($meta['recheck'] ?? null) ? $meta['recheck'] : null;

            return ['text' => Phrases::t('live_redacted', $lang, ['time' => self::istShort((string) ($meta['checkedAt'] ?? $m['created_at']))]), 'redacted' => true,
                'options' => $re === null ? [] : [['label' => Phrases::t('o_check_again', $lang), 'action' => $re]]] + $base;
        }

        return ['text' => $m['content']] + $base;
    }

    private static function istShort(string $utc): string
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(Clock::BUSINESS_TZ))->format('d M, h:i A');
        } catch (\Throwable) {
            return $utc;
        }
    }
}
