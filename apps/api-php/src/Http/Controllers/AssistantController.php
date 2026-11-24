<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Assistant\AssistantService;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;

/**
 * P22 — SADMS Help Assistant (guided help, read-only, no AI). Admin, Sales Executive and Driver only (route + here).
 * No user, tenant or role is ever read from the request: AssistantService takes them from Auth. Conversation ids in
 * the path are checked for ownership by the service on every call.
 */
final class AssistantController
{
    private const ROLES = ['SUPER_ADMIN', 'SALES_EXECUTIVE', 'DRIVER'];

    public function bootstrap(Request $request): never
    {
        Auth::requireRole(...self::ROLES);
        Response::json(AssistantService::bootstrap($request->query('lang')));
    }

    public function preferences(Request $request): never
    {
        Auth::requireRole(...self::ROLES);
        Response::json(AssistantService::setLanguage($request->input('language')));
    }

    public function conversations(Request $request): never
    {
        Auth::requireRole(...self::ROLES);
        Response::json(AssistantService::listConversations());
    }

    public function show(Request $request, array $params): never
    {
        Auth::requireRole(...self::ROLES);
        Response::json(AssistantService::conversation((string) ($params['id'] ?? '')));
    }

    public function destroy(Request $request, array $params): never
    {
        Auth::requireRole(...self::ROLES);
        AssistantService::deleteConversation((string) ($params['id'] ?? ''));
        Response::noContent();
    }

    public function ask(Request $request): never
    {
        Auth::requireRole(...self::ROLES);
        $in = $request->all();
        Response::json(AssistantService::ask([
            'conversationId' => $in['conversationId'] ?? null,
            'message' => $in['message'] ?? null,
            'action' => $in['action'] ?? null,
            'label' => $in['label'] ?? null,
            'expect' => $in['expect'] ?? null,
            'language' => $in['language'] ?? null,
            'context' => $in['context'] ?? null,
        ]));
    }
}
