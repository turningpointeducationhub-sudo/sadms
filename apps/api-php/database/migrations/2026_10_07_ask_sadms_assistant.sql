-- M11 (P22) — "SADMS Help Assistant" (guided help, no AI): per-user conversations, language preference, usage counts.
--
-- The assistant is READ-ONLY towards business data: it never writes orders, payments, deliveries, stock or settings.
-- These four tables hold only its own state:
--   assistant_preferences   one row per user: chosen language (en / hi / mr).
--   assistant_conversations owned by exactly one user in one tenant; every read/write checks tenant_id + user_id.
--   assistant_messages      the user's questions/button choices and the assistant's STATIC help answers. Answers that
--                           contained live SADMS figures are stored WITHOUT their text (only "check again" metadata),
--                           so history never shows figures the user may no longer be allowed to see. Deleted with the
--                           conversation; purged after ASSISTANT_RETENTION_DAYS (default 90) by scripts/assistant_purge.php.
--   assistant_usage         one row per request: topic (intent), number of lookups, outcome, latency — used for rate
--                           limits and usage review. Holds NO question or answer text. (No AI, so no tokens or cost.)
--
-- Additive only; idempotent (CREATE TABLE IF NOT EXISTS). Apply BEFORE deploying the P22 backend.

CREATE TABLE IF NOT EXISTS assistant_preferences (
  user_id     CHAR(36)    NOT NULL,
  tenant_id   CHAR(36)    NOT NULL,
  language    VARCHAR(5)  NOT NULL DEFAULT 'en',
  updated_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (user_id),
  KEY ix_assistant_preferences_tenant (tenant_id),
  CONSTRAINT fk_assistant_preferences_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT chk_assistant_preferences_language CHECK (language IN ('en', 'hi', 'mr'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assistant_conversations (
  id          CHAR(36)     NOT NULL,
  tenant_id   CHAR(36)     NOT NULL,
  user_id     CHAR(36)     NOT NULL,
  language    VARCHAR(5)   NOT NULL DEFAULT 'en',
  title       VARCHAR(120) NULL,
  created_at  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_assistant_conversations_owner (tenant_id, user_id, updated_at),
  CONSTRAINT fk_assistant_conversations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assistant_messages (
  id              CHAR(36)    NOT NULL,
  conversation_id CHAR(36)    NOT NULL,
  tenant_id       CHAR(36)    NOT NULL,
  user_id         CHAR(36)    NOT NULL,
  role            VARCHAR(10) NOT NULL,
  content         TEXT        NOT NULL,
  meta            TEXT        NULL,
  created_at      DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_assistant_messages_conversation (conversation_id, created_at),
  CONSTRAINT fk_assistant_messages_conversation FOREIGN KEY (conversation_id) REFERENCES assistant_conversations (id) ON DELETE CASCADE,
  CONSTRAINT chk_assistant_messages_role CHECK (role IN ('user', 'assistant'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assistant_usage (
  id                CHAR(36)      NOT NULL,
  tenant_id         CHAR(36)      NOT NULL,
  user_id           CHAR(36)      NOT NULL,
  conversation_id   CHAR(36)      NULL,
  intent            VARCHAR(40)   NULL,
  lookups           INT UNSIGNED  NOT NULL DEFAULT 0,
  outcome           VARCHAR(40)   NOT NULL,
  latency_ms        INT UNSIGNED  NOT NULL DEFAULT 0,
  created_at        DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_assistant_usage_user_time (tenant_id, user_id, created_at),
  KEY ix_assistant_usage_tenant_time (tenant_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
