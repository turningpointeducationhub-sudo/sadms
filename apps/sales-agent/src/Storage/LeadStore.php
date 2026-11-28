<?php

declare(strict_types=1);

namespace SalesAgent\Storage;

/**
 * One lead per conversation. save_lead updates it; notes accumulate instead of being replaced.
 */
final class LeadStore
{
    public const FIELDS = [
        'name', 'phone', 'email', 'business_name', 'city', 'state', 'role', 'business_type', 'products',
        'salesmen_count', 'drivers_count', 'retailers_count', 'vehicles_count', 'current_system',
        'pain_points', 'interest_level', 'preferred_language', 'consent_to_contact', 'notes',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByConversation(string $conversationId): ?array
    {
        return $this->db->one('SELECT * FROM sa_leads WHERE conversation_id = :c', ['c' => $conversationId]);
    }

    /**
     * @param array<string, mixed> $fields cleaned values (see LeadValidator)
     * @return array<string, mixed> the lead after the update
     */
    public function upsert(string $conversationId, string $channel, array $fields): array
    {
        $now = Database::nowUtc();
        $fields = array_intersect_key($fields, array_flip(self::FIELDS));
        if (array_key_exists('consent_to_contact', $fields)) {
            $fields['consent_to_contact'] = $fields['consent_to_contact'] ? 1 : 0;
        }
        $existing = $this->findByConversation($conversationId);
        if ($existing === null) {
            $this->db->insertIgnore('sa_leads', ['conversation_id' => $conversationId, 'channel' => $channel, 'created_at' => $now, 'updated_at' => $now]);
            $existing = $this->findByConversation($conversationId) ?? throw new \RuntimeException('Could not create lead');
        }
        if (isset($fields['notes'])) {
            $previous = trim((string) ($existing['notes'] ?? ''));
            if ($previous !== '' && !str_contains($previous, (string) $fields['notes'])) {
                $fields['notes'] = mb_substr($previous . "\n" . $fields['notes'], -4000);
            } elseif ($previous !== '') {
                unset($fields['notes']);
            }
        }
        if ($fields !== []) {
            $set = [];
            $params = ['c' => $conversationId, 'u' => $now];
            foreach ($fields as $column => $value) {
                $set[] = "{$column} = :f_{$column}";
                $params['f_' . $column] = $value;
            }
            $this->db->run('UPDATE sa_leads SET ' . implode(', ', $set) . ', updated_at = :u WHERE conversation_id = :c', $params);
        }

        return $this->findByConversation($conversationId) ?? $existing;
    }

    public function markNotified(string $conversationId): void
    {
        $this->db->run('UPDATE sa_leads SET notified_at = :n WHERE conversation_id = :c', ['n' => Database::nowUtc(), 'c' => $conversationId]);
    }

    public function recordDemo(string $conversationId, string $preferredTime, string $mode): void
    {
        $this->db->run(
            'UPDATE sa_leads SET demo_requested = 1, demo_preferred_time = :t, demo_mode = :m, updated_at = :u WHERE conversation_id = :c',
            ['t' => $preferredTime, 'm' => $mode, 'u' => Database::nowUtc(), 'c' => $conversationId],
        );
    }

    public function recordHandoff(string $conversationId, string $reason, string $urgency): void
    {
        $this->db->run(
            'UPDATE sa_leads SET handoff_requested = 1, handoff_reason = :r, handoff_urgency = :g, updated_at = :u WHERE conversation_id = :c',
            ['r' => $reason, 'g' => $urgency, 'u' => Database::nowUtc(), 'c' => $conversationId],
        );
    }

    /** @return list<array<string, mixed>> newest first */
    public function latest(int $limit = 200, int $offset = 0): array
    {
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);

        return $this->db->all("SELECT * FROM sa_leads ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}");
    }
}
