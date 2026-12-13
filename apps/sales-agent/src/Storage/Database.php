<?php

declare(strict_types=1);

namespace SalesAgent\Storage;

/**
 * PDO wrapper that works on SQLite (default, zero setup) and MySQL/MariaDB (what Hostinger offers).
 * Creates its own tables on first use.
 */
final class Database
{
    private bool $migrated = false;

    public function __construct(public readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        if ($this->driver() === 'sqlite') {
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }
    }

    public static function connect(string $dsn, string $user = '', string $password = ''): self
    {
        if (str_starts_with($dsn, 'sqlite:')) {
            $path = substr($dsn, 7);
            if ($path !== ':memory:' && !is_dir(dirname($path))) {
                @mkdir(dirname($path), 0700, true);
            }
        }
        if (str_starts_with($dsn, 'mysql:') && !str_contains($dsn, 'charset=')) {
            $dsn .= ';charset=utf8mb4';
        }
        $db = new self(new \PDO($dsn, $user !== '' ? $user : null, $password !== '' ? $password : null, [\PDO::ATTR_TIMEOUT => 5]));
        $db->migrate();

        return $db;
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * INSERT that silently skips a row whose primary/unique key exists. Returns true when inserted.
     *
     * @param array<string, mixed> $row
     */
    public function insertIgnore(string $table, array $row): bool
    {
        $columns = array_keys($row);
        $verb = $this->driver() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $sql = sprintf(
            '%s INTO %s (%s) VALUES (%s)',
            $verb,
            $table,
            implode(', ', $columns),
            implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)),
        );

        return $this->run($sql, $row)->rowCount() === 1;
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row): int
    {
        $columns = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)),
        );
        $this->run($sql, $row);

        return (int) $this->pdo->lastInsertId();
    }

    public function migrate(): void
    {
        if ($this->migrated) {
            return;
        }
        $sqlite = $this->driver() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $text = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $statements = [
            "CREATE TABLE IF NOT EXISTS sa_conversations (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                channel VARCHAR(16) NOT NULL,
                external_user VARCHAR(64) NULL,
                prompt_version VARCHAR(32) NOT NULL,
                messages_json {$text} NOT NULL,
                user_turns INT NOT NULL DEFAULT 0,
                last_note_date VARCHAR(10) NULL,
                busy_until BIGINT NULL,
                client_ip VARCHAR(45) NULL,
                page_url VARCHAR(500) NULL,
                input_tokens BIGINT NOT NULL DEFAULT 0,
                output_tokens BIGINT NOT NULL DEFAULT 0,
                cache_read_tokens BIGINT NOT NULL DEFAULT 0,
                cache_write_tokens BIGINT NOT NULL DEFAULT 0,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",
            "CREATE TABLE IF NOT EXISTS sa_leads (
                id {$id},
                conversation_id VARCHAR(64) NOT NULL UNIQUE,
                channel VARCHAR(16) NOT NULL,
                name VARCHAR(100) NULL,
                phone VARCHAR(20) NULL,
                email VARCHAR(254) NULL,
                business_name VARCHAR(150) NULL,
                city VARCHAR(80) NULL,
                state VARCHAR(80) NULL,
                role VARCHAR(80) NULL,
                business_type VARCHAR(30) NULL,
                products VARCHAR(300) NULL,
                salesmen_count INT NULL,
                drivers_count INT NULL,
                retailers_count INT NULL,
                vehicles_count INT NULL,
                current_system VARCHAR(300) NULL,
                pain_points VARCHAR(600) NULL,
                interest_level VARCHAR(10) NULL,
                preferred_language VARCHAR(10) NULL,
                consent_to_contact SMALLINT NULL,
                notes {$text} NULL,
                demo_requested SMALLINT NOT NULL DEFAULT 0,
                demo_preferred_time VARCHAR(200) NULL,
                demo_mode VARCHAR(20) NULL,
                handoff_requested SMALLINT NOT NULL DEFAULT 0,
                handoff_reason VARCHAR(500) NULL,
                handoff_urgency VARCHAR(10) NULL,
                notified_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",
            "CREATE TABLE IF NOT EXISTS sa_pending_inbound (
                id {$id},
                conversation_id VARCHAR(64) NOT NULL,
                body {$text} NOT NULL,
                created_at BIGINT NOT NULL
            ){$suffix}",
            "CREATE TABLE IF NOT EXISTS sa_rate_events (
                id {$id},
                bucket VARCHAR(120) NOT NULL,
                created_at BIGINT NOT NULL
            ){$suffix}",
            "CREATE TABLE IF NOT EXISTS sa_processed_messages (
                id VARCHAR(128) NOT NULL PRIMARY KEY,
                created_at BIGINT NOT NULL
            ){$suffix}",
            "CREATE TABLE IF NOT EXISTS sa_daily_usage (
                day VARCHAR(10) NOT NULL PRIMARY KEY,
                api_calls INT NOT NULL DEFAULT 0,
                input_tokens BIGINT NOT NULL DEFAULT 0,
                output_tokens BIGINT NOT NULL DEFAULT 0,
                cache_read_tokens BIGINT NOT NULL DEFAULT 0,
                cache_write_tokens BIGINT NOT NULL DEFAULT 0
            ){$suffix}",
        ];
        foreach ($statements as $sql) {
            $this->pdo->exec($sql);
        }
        $indexes = [
            ['sa_rate_events', 'idx_sa_rate_bucket', 'bucket, created_at'],
            ['sa_pending_inbound', 'idx_sa_pending_conv', 'conversation_id, id'],
            ['sa_leads', 'idx_sa_leads_created', 'created_at'],
        ];
        foreach ($indexes as [$table, $name, $columns]) {
            try {
                $this->pdo->exec($sqlite
                    ? "CREATE INDEX IF NOT EXISTS {$name} ON {$table} ({$columns})"
                    : "CREATE INDEX {$name} ON {$table} ({$columns})");
            } catch (\PDOException) {
                // MySQL has no IF NOT EXISTS for indexes; an existing index throws, which is fine.
            }
        }
        $this->migrated = true;
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
