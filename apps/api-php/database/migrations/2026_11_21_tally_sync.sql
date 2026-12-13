-- Tally sync agent — sync queue, agent tokens (LOCAL ONLY, 2026-11-21; not applied to production).
--
-- What this is for: a small program (tools/tally-agent) runs on the office PC where TallyPrime is open. It asks SADMS
-- for work over HTTPS, posts Tally XML to TallyPrime on that PC (http://localhost:9000) and reports TallyPrime's answer
-- back. SADMS decides WHAT to send and builds every XML document (TallyDocuments); the agent only carries it.
--
-- Additive only: three new tables, no existing table, column or row is touched. The sync READS invoices, order_items,
-- credit_notes, payments, refunds, retailers and products and never writes to any of them. Settings live in the
-- existing per-tenant `settings` table (key 'tally.sync', JSON), the same way PaymentSettings stores the UPI details —
-- no column for them here.
--
-- tally_sync_jobs: one row per thing that must reach Tally (a master such as a party ledger or stock item, or a voucher
-- such as a sales invoice, credit note, receipt or refund, or the cancellation of one already sent). The planner
-- (TallySyncPlanner) discovers work from the source tables, so no existing write path had to change. One row per
-- (tenant, entity_type, entity_key) — the unique key is what stops the same invoice being queued twice. A row is never
-- deleted: SYNCED rows are the record of what was sent (request_gz holds the exact XML, compressed) and what TallyPrime
-- answered (response_gz).
--
-- tally_sync_job_deps: which jobs must be in Tally first (a voucher needs its party ledger, stock items and tax ledgers;
-- a receipt needs its invoice). Only an optimisation for picking ready jobs — readiness is re-checked when a job is
-- handed to the agent.
--
-- tally_agent_tokens: the agent's credential. Only the SHA-256 of the token is stored; the token itself is shown once
-- when created. A revoked token is refused on the next request.
--
-- Idempotent (re-runnable): CREATE TABLE IF NOT EXISTS only. DEPLOY ORDER: apply BEFORE the backend code that reads it.
CREATE TABLE IF NOT EXISTS tally_sync_jobs (
  id                   CHAR(36)      NOT NULL,
  tenant_id            CHAR(36)      NOT NULL,
  -- UNIT | LEDGER | STOCK_ITEM | PARTY | SALES_INVOICE | CREDIT_NOTE | RECEIPT | REFUND
  -- | SALES_INVOICE_CANCEL | CREDIT_NOTE_CANCEL | RECEIPT_CANCEL | REFUND_CANCEL
  entity_type          VARCHAR(30)   NOT NULL,
  -- The source row id (invoices.id, payments.id, retailers.id, products.id, ...), or for UNIT the unit code and for
  -- LEDGER the Tally ledger name.
  entity_key           VARCHAR(191)  NOT NULL,
  label                VARCHAR(200)  NOT NULL,
  -- India business date of the voucher (NULL for masters).
  document_date        DATE          NULL,
  amount               DECIMAL(14,2) NULL,
  -- Masters: the name used in Tally, decided once when first queued and kept, so later SADMS edits never split one
  -- party into two Tally ledgers. Vouchers: NULL.
  tally_name           VARCHAR(200)  NULL,
  -- Vouchers: the voucher number used in Tally (invoice / credit-note number as issued; RCT/00001-style for receipts
  -- and RFD/00001-style for refund payments, which have no SADMS number). seq_no orders those generated numbers.
  voucher_number       VARCHAR(60)   NULL,
  seq_no               INT           NULL,
  -- Small JSON for details fixed at queue time (a ledger's role, a stock item's unit, a cancellation's reason).
  meta_json            TEXT          NULL,
  priority             SMALLINT      NOT NULL,
  status               ENUM('PENDING','IN_FLIGHT','SYNCED','FAILED','SKIPPED') NOT NULL DEFAULT 'PENDING',
  status_reason        VARCHAR(1000) NULL,
  error_code           VARCHAR(60)   NULL,
  attempts             INT           NOT NULL DEFAULT 0,
  next_attempt_at      DATETIME(3)   NULL,
  lease_token          CHAR(64)      NULL,
  lease_expires_at     DATETIME(3)   NULL,
  leased_by_token_id   CHAR(36)      NULL,
  last_attempt_at      DATETIME(3)   NULL,
  synced_at            DATETIME(3)   NULL,
  tally_result         VARCHAR(500)  NULL,
  request_sha256       CHAR(64)      NULL,
  request_gz           MEDIUMBLOB    NULL,
  response_gz          MEDIUMBLOB    NULL,
  resolved_by_user_id  CHAR(36)      NULL,
  created_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at           DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_tally_sync_jobs_entity (tenant_id, entity_type, entity_key),
  KEY ix_tally_sync_jobs_queue (tenant_id, status, priority, document_date),
  KEY ix_tally_sync_jobs_type (tenant_id, entity_type, status),
  KEY ix_tally_sync_jobs_name (tenant_id, entity_type, tally_name),
  CONSTRAINT fk_tally_sync_jobs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tally_sync_job_deps (
  job_id             CHAR(36) NOT NULL,
  depends_on_job_id  CHAR(36) NOT NULL,
  PRIMARY KEY (job_id, depends_on_job_id),
  KEY ix_tally_sync_job_deps_dep (depends_on_job_id),
  CONSTRAINT fk_tally_sync_job_deps_job FOREIGN KEY (job_id) REFERENCES tally_sync_jobs (id) ON DELETE CASCADE,
  CONSTRAINT fk_tally_sync_job_deps_dep FOREIGN KEY (depends_on_job_id) REFERENCES tally_sync_jobs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tally_agent_tokens (
  id                  CHAR(36)     NOT NULL,
  tenant_id           CHAR(36)     NOT NULL,
  name                VARCHAR(100) NOT NULL,
  token_sha256        CHAR(64)     NOT NULL,
  -- Last four characters, so the admin can tell tokens apart without the token being stored.
  token_hint          VARCHAR(8)   NOT NULL,
  created_by_user_id  CHAR(36)     NOT NULL,
  created_at          DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  revoked_at          DATETIME(3)  NULL,
  revoked_by_user_id  CHAR(36)     NULL,
  -- Heartbeat: written on every agent request.
  last_seen_at        DATETIME(3)  NULL,
  last_seen_ip        VARCHAR(45)  NULL,
  agent_version       VARCHAR(40)  NULL,
  agent_host          VARCHAR(120) NULL,
  tally_status_json   TEXT         NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tally_agent_tokens_hash (token_sha256),
  KEY ix_tally_agent_tokens_tenant (tenant_id, revoked_at),
  CONSTRAINT fk_tally_agent_tokens_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
