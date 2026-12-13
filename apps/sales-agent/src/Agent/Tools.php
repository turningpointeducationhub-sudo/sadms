<?php

declare(strict_types=1);

namespace SalesAgent\Agent;

use SalesAgent\Clock;
use SalesAgent\Config;
use SalesAgent\Logger;
use SalesAgent\Notify\Notifier;
use SalesAgent\Pricing;
use SalesAgent\Storage\LeadStore;

/**
 * The four tools the agent can use, and the server-side code that runs them. Tool inputs come from
 * the model, so they are validated here before anything is stored or sent.
 */
final class Tools
{
    public function __construct(
        private readonly Config $config,
        private readonly LeadStore $leads,
        private readonly Pricing $pricing,
        private readonly Notifier $notifier,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Tool definitions in API wire format. Keep the order and wording stable: a change alters the
     * prompt version (and the prompt cache) for every conversation.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'save_lead',
                'description' => 'Save or update this prospect\'s contact and business details. Call it as soon as the visitor shares any of them (name, mobile number, business, city, team size, how they work today, what they need), and again whenever you learn more; it updates the same lead for this conversation. Include only what the visitor actually said. Set consent_to_contact only from their explicit answer.',
                'strict' => true,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'The person\'s name'],
                        'phone' => ['type' => 'string', 'description' => 'Mobile number as the visitor gave it, e.g. 98xxxxxxxx or +91 98xxxxxxxx'],
                        'email' => ['type' => 'string'],
                        'business_name' => ['type' => 'string'],
                        'city' => ['type' => 'string'],
                        'state' => ['type' => 'string'],
                        'role' => ['type' => 'string', 'description' => 'Their role, e.g. owner, partner, manager, accountant'],
                        'business_type' => ['type' => 'string', 'enum' => LeadValidator::ENUMS['business_type']],
                        'products' => ['type' => 'string', 'description' => 'What they distribute'],
                        'salesmen_count' => ['type' => 'integer'],
                        'drivers_count' => ['type' => 'integer'],
                        'retailers_count' => ['type' => 'integer', 'description' => 'Number of shops they supply'],
                        'vehicles_count' => ['type' => 'integer'],
                        'current_system' => ['type' => 'string', 'description' => 'How they work today, e.g. order book, WhatsApp, Excel, Tally, another app'],
                        'pain_points' => ['type' => 'string', 'description' => 'Their main problems, in short'],
                        'interest_level' => ['type' => 'string', 'enum' => LeadValidator::ENUMS['interest_level'], 'description' => 'hot = wants a demo or price for a decision soon; warm = interested, no timing; cold = just looking'],
                        'preferred_language' => ['type' => 'string', 'enum' => LeadValidator::ENUMS['preferred_language']],
                        'consent_to_contact' => ['type' => 'boolean', 'description' => 'True only if the visitor agreed that the team may call or WhatsApp them'],
                        'notes' => ['type' => 'string', 'description' => 'Anything else the sales team should know, including requested features SADMS lacks and their timing'],
                    ],
                    'required' => [],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'calculate_quote',
                'description' => 'Calculate a price estimate from the official price list. Call it whenever the visitor asks what SADMS would cost for their team, and use only its numbers. Field users are salesmen plus drivers who need their own login.',
                'strict' => true,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'field_users' => ['type' => 'integer', 'description' => 'Salesmen plus drivers who each need a login'],
                        'billing' => ['type' => 'string', 'enum' => ['annual', 'monthly'], 'description' => 'annual = billed yearly in advance at the lower monthly rate; monthly = billed every month'],
                        'include_launch_offer' => ['type' => 'boolean', 'description' => 'Include the current launch offer, if one is running'],
                    ],
                    'required' => ['field_users', 'billing'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'request_demo',
                'description' => 'Record that the visitor wants a free demo. Call it once they agree to a demo and you can reach them (their mobile number is saved, or the chat is on WhatsApp). Pass their preferred day and time in their own words. The team confirms the slot; the demo is not booked until they do.',
                'strict' => true,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'preferred_time' => ['type' => 'string', 'description' => 'Preferred day and time in the visitor\'s words, e.g. "tomorrow 11 am" or "Monday evening"'],
                        'mode' => ['type' => 'string', 'enum' => ['google_meet', 'whatsapp_video', 'phone_call', 'in_person']],
                        'notes' => ['type' => 'string', 'description' => 'What they most want to see in the demo'],
                    ],
                    'required' => ['preferred_time', 'mode'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'handoff_to_human',
                'description' => 'Alert the sales team that a person should take over this conversation. Call it when the visitor asks for a human, is unhappy, asks about contracts, payment terms or custom development, needs a custom quotation, or is an existing customer who needs support.',
                'strict' => true,
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'reason' => ['type' => 'string', 'description' => 'Why a person should step in, in one or two sentences'],
                        'urgency' => ['type' => 'string', 'enum' => ['normal', 'high']],
                    ],
                    'required' => ['reason', 'urgency'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * Runs one tool call.
     *
     * @param array<string, mixed> $input
     * @return array{0: string, 1: bool} [JSON result for the model, is_error]
     */
    public function execute(string $name, array $input, ConversationContext $ctx): array
    {
        try {
            return match ($name) {
                'save_lead' => $this->saveLead($input, $ctx),
                'calculate_quote' => $this->calculateQuote($input),
                'request_demo' => $this->requestDemo($input, $ctx),
                'handoff_to_human' => $this->handoff($input, $ctx),
                default => [self::json(['ok' => false, 'error' => "Unknown tool {$name}"]), true],
            };
        } catch (\Throwable $e) {
            $this->logger->error('tool_failed', ['tool' => $name, 'conversation' => $ctx->conversationId, 'error' => $e->getMessage()]);

            return [self::json(['ok' => false, 'error' => 'The tool failed on our side. Carry on without it and offer the team\'s contact details.']), true];
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: bool}
     */
    private function saveLead(array $input, ConversationContext $ctx): array
    {
        [$fields, $problems] = LeadValidator::clean($input);
        if (!isset($fields['phone']) && $ctx->knownPhone !== null) {
            $existing = $this->leads->findByConversation($ctx->conversationId);
            if ($existing === null || empty($existing['phone'])) {
                $fields['phone'] = $ctx->knownPhone;
            }
        }
        $lead = $this->leads->upsert($ctx->conversationId, $ctx->channel, $fields);
        $this->notifyNewLeadOnce($lead);

        $result = ['ok' => $problems === [], 'saved_fields' => array_keys($fields)];
        if ($problems !== []) {
            $result['problems'] = $problems;
            $result['note'] = 'The other details were saved.';
        }

        return [self::json($result), $problems !== []];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: bool}
     */
    private function calculateQuote(array $input): array
    {
        $users = $input['field_users'] ?? null;
        if (!is_int($users) || $users < 1 || $users > 100000) {
            return [self::json(['ok' => false, 'error' => 'field_users must be a whole number of at least 1']), true];
        }
        $billing = $input['billing'] ?? 'annual';
        if (!in_array($billing, ['annual', 'monthly'], true)) {
            return [self::json(['ok' => false, 'error' => "billing must be 'annual' or 'monthly'"]), true];
        }
        $includeOffer = !array_key_exists('include_launch_offer', $input) || $input['include_launch_offer'] === true;

        return [self::json(['ok' => true] + $this->pricing->quote($users, $billing, $includeOffer, $this->clock->now())), false];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: bool}
     */
    private function requestDemo(array $input, ConversationContext $ctx): array
    {
        $time = is_string($input['preferred_time'] ?? null) ? LeadValidator::text($input['preferred_time'], 200) : '';
        $mode = $input['mode'] ?? '';
        if ($time === '' || !in_array($mode, ['google_meet', 'whatsapp_video', 'phone_call', 'in_person'], true)) {
            return [self::json(['ok' => false, 'error' => 'preferred_time and a valid mode are required']), true];
        }
        $lead = $this->leads->findByConversation($ctx->conversationId);
        $phone = $lead['phone'] ?? $ctx->knownPhone;
        if (empty($phone)) {
            return [self::json([
                'ok' => false,
                'error' => 'No way to reach the visitor yet. Ask for their mobile number and permission to contact them, call save_lead, then call request_demo again.',
            ]), true];
        }
        $fields = isset($input['notes']) && is_string($input['notes']) ? ['notes' => 'Demo wish: ' . LeadValidator::text($input['notes'], 600)] : [];
        if (empty($lead['phone'])) {
            $fields['phone'] = $phone;
        }
        $this->leads->upsert($ctx->conversationId, $ctx->channel, $fields);
        $this->leads->recordDemo($ctx->conversationId, $time, $mode);
        $lead = $this->leads->findByConversation($ctx->conversationId) ?? [];
        $this->notifier->leadEvent(Notifier::DEMO_REQUEST, $lead, ['preferred_time' => $time, 'demo_mode' => $mode]);
        if (empty($lead['notified_at'])) {
            $this->leads->markNotified($ctx->conversationId);
        }

        return [self::json([
            'ok' => true,
            'message' => 'Demo request recorded and the team alerted. Tell the visitor the team will call or WhatsApp to confirm the slot.',
        ]), false];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: bool}
     */
    private function handoff(array $input, ConversationContext $ctx): array
    {
        $reason = is_string($input['reason'] ?? null) ? LeadValidator::text($input['reason'], 500) : '';
        $urgency = ($input['urgency'] ?? 'normal') === 'high' ? 'high' : 'normal';
        if ($reason === '') {
            $reason = 'Visitor asked to speak to a person';
        }
        $fields = [];
        $existing = $this->leads->findByConversation($ctx->conversationId);
        if (($existing === null || empty($existing['phone'])) && $ctx->knownPhone !== null) {
            $fields['phone'] = $ctx->knownPhone;
        }
        $this->leads->upsert($ctx->conversationId, $ctx->channel, $fields);
        $this->leads->recordHandoff($ctx->conversationId, $reason, $urgency);
        $lead = $this->leads->findByConversation($ctx->conversationId) ?? [];
        $this->notifier->leadEvent(Notifier::HANDOFF, $lead, ['reason' => $reason, 'urgency' => $urgency]);
        if (empty($lead['notified_at'])) {
            $this->leads->markNotified($ctx->conversationId);
        }

        $contact = array_filter([
            'phone' => $this->config->salesPhone,
            'whatsapp' => $this->config->salesWhatsapp !== '' ? 'https://wa.me/' . $this->config->salesWhatsapp : '',
            'email' => $this->config->salesEmail,
            'hours' => $this->config->supportHours,
        ]);
        $reachable = !empty($lead['phone']);

        return [self::json([
            'ok' => true,
            'team_alerted' => true,
            'visitor_reachable' => $reachable,
            'contact_details_to_share' => $contact,
            'message' => $reachable
                ? 'The team has been alerted and will contact the visitor. You may also share the contact details.'
                : 'The team has been alerted, but has no number for the visitor. Share the contact details, or ask for a mobile number if they want a call back.',
        ]), false];
    }

    /** @param array<string, mixed> $lead */
    private function notifyNewLeadOnce(array $lead): void
    {
        if (!empty($lead['notified_at']) || empty($lead['phone'])) {
            return;
        }
        $this->notifier->leadEvent(Notifier::NEW_LEAD, $lead);
        $this->leads->markNotified((string) $lead['conversation_id']);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
