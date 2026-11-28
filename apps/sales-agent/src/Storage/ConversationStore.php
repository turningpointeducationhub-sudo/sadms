<?php

declare(strict_types=1);

namespace SalesAgent\Storage;

/**
 * Conversations, stored as the exact Messages API history (append-only, thinking blocks verbatim),
 * plus a short-lived "busy" lock so two requests never answer the same conversation at once.
 */
final class ConversationStore
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{client_ip?: string, page_url?: string, external_user?: string} $context
     * @return array<string, mixed> the row, with 'messages' decoded
     */
    public function findOrCreate(string $id, string $channel, string $promptVersion, array $context = []): array
    {
        $row = $this->find($id);
        if ($row !== null) {
            return $row;
        }
        $now = Database::nowUtc();
        $this->db->insertIgnore('sa_conversations', [
            'id' => $id,
            'channel' => $channel,
            'external_user' => $context['external_user'] ?? null,
            'prompt_version' => $promptVersion,
            'messages_json' => '[]',
            'user_turns' => 0,
            'client_ip' => isset($context['client_ip']) ? substr($context['client_ip'], 0, 45) : null,
            'page_url' => isset($context['page_url']) ? mb_substr($context['page_url'], 0, 500) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($id) ?? throw new \RuntimeException('Could not create conversation');
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $row = $this->db->one('SELECT * FROM sa_conversations WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return null;
        }
        $messages = json_decode((string) $row['messages_json'], true);
        $row['messages'] = is_array($messages) ? $messages : [];
        $row['user_turns'] = (int) $row['user_turns'];

        return $row;
    }

    /** Takes the conversation's lock for up to $seconds. False when another request holds it. */
    public function acquire(string $id, int $now, int $seconds = 120): bool
    {
        return $this->db->run(
            'UPDATE sa_conversations SET busy_until = :until WHERE id = :id AND (busy_until IS NULL OR busy_until < :now)',
            ['until' => $now + $seconds, 'id' => $id, 'now' => $now],
        )->rowCount() === 1;
    }

    public function release(string $id): void
    {
        $this->db->run('UPDATE sa_conversations SET busy_until = NULL WHERE id = :id', ['id' => $id]);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array{input?: int, output?: int, cache_read?: int, cache_write?: int} $usage
     */
    public function save(string $id, array $messages, string $promptVersion, int $userTurns, ?string $lastNoteDate, array $usage): void
    {
        $this->db->run(
            'UPDATE sa_conversations SET messages_json = :m, prompt_version = :v, user_turns = :t, last_note_date = :d,
                input_tokens = input_tokens + :i, output_tokens = output_tokens + :o,
                cache_read_tokens = cache_read_tokens + :cr, cache_write_tokens = cache_write_tokens + :cw,
                updated_at = :u
             WHERE id = :id',
            [
                'm' => json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'v' => $promptVersion,
                't' => $userTurns,
                'd' => $lastNoteDate,
                'i' => $usage['input'] ?? 0,
                'o' => $usage['output'] ?? 0,
                'cr' => $usage['cache_read'] ?? 0,
                'cw' => $usage['cache_write'] ?? 0,
                'u' => Database::nowUtc(),
                'id' => $id,
            ],
        );
    }

    /** Queue an inbound WhatsApp message; the conversation's worker drains the queue in order. */
    public function addPending(string $conversationId, string $body, int $now): void
    {
        $this->db->insert('sa_pending_inbound', ['conversation_id' => $conversationId, 'body' => $body, 'created_at' => $now]);
    }

    /** @return list<string> queued messages, removed from the queue */
    public function takePending(string $conversationId): array
    {
        $rows = $this->db->all(
            'SELECT id, body FROM sa_pending_inbound WHERE conversation_id = :c ORDER BY id',
            ['c' => $conversationId],
        );
        if ($rows === []) {
            return [];
        }
        $bodies = [];
        foreach ($rows as $row) {
            $this->db->run('DELETE FROM sa_pending_inbound WHERE id = :id', ['id' => $row['id']]);
            $bodies[] = (string) $row['body'];
        }

        return $bodies;
    }

    public function hasPending(string $conversationId): bool
    {
        return $this->db->one('SELECT 1 AS x FROM sa_pending_inbound WHERE conversation_id = :c LIMIT 1', ['c' => $conversationId]) !== null;
    }

    /** Deletes conversations (and their leads' links stay) older than the given UTC date. */
    public function purgeOlderThan(string $utcDateTime): int
    {
        return $this->db->run('DELETE FROM sa_conversations WHERE updated_at < :d', ['d' => $utcDateTime])->rowCount();
    }
}
