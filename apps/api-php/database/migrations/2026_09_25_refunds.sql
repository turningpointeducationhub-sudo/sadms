-- Refund register — records a completed, external (cash/bank) payout of money owed back to a retailer
-- because a credit note reduced what they owed below what they had already paid.
--
-- ---------------------------------------------------------------------
-- Why this exists
-- ---------------------------------------------------------------------
--
-- CreditNoteService::issue() has no awareness of payment position (see
-- BUSINESS_DECISION_credit_note_and_payment.md's 2026-09-25 clarification): once a credit note is issued
-- against an order that was paid at or above its net receivable, the retailer is owed money back. Until now
-- SADMS had no way to record that anything was ever paid back — this table is that record, and nothing more.
--
-- Policy (owner decision, 2026-09-25): actual refunds happen OUTSIDE SADMS, by cash or bank transfer, made
-- manually. This table records that a completed payout already happened — it never initiates, schedules, or
-- represents a transfer itself, and this migration adds no payment-gateway integration of any kind.
--
-- ---------------------------------------------------------------------
-- Shape
-- ---------------------------------------------------------------------
--
-- Deliberately additive-only: no column on `orders`, `payments`, `credit_notes`, or `retailers` changes; no
-- existing row is touched. `orders.paid_amount` is NOT redefined and this table is never read by
-- PaymentService::syncOrderCache() — the exact same "payments is the source of truth for money RECEIVED,
-- untouched by adjustment features" boundary CreditNoteService's own doc comment already draws for credit
-- notes, extended here for money PAID OUT.
--
-- A refund is never a reversal of the original payment receipt — `payments` rows this refund is answering to
-- are never touched, exactly as the owner's policy states ("Original valid payment receipts remain intact").
--
-- `credit_note_id` is the "relevant credit-note linkage" the owner asked for: which issued credit note this
-- payout is primarily answering, for traceability. It is NOT the amount ceiling — refund-due is computed at
-- the ORDER level (RefundService::availableRefundDue(), the same shared calculation
-- CreditNoteService::financialPositionForOrder() exposes to the read screen), because an order can carry
-- several credit notes and a retailer's money position is a single, per-order figure, never a per-note one.
--
-- No hard delete, no UPDATE to amount/payout_date/method/reference/notes once written — a mistake is
-- corrected the same narrow way PaymentService::reverse() corrects a payment, EXCEPT a refund correction is
-- never called a "reversal": reversing a PAYMENT states money was never received (accurate — it wasn't); a
-- refund row, once its money has actually left the business, cannot be un-paid by editing a database row, so
-- "correcting" one only ever means "this specific row was a recording mistake" (wrong amount typed, wrong
-- date, duplicate entry) — never "the payout didn't happen." A corrected row is excluded from every SUM used
-- to compute completed-refund totals (`corrected_at IS NULL` is the same filter `reversed_at IS NULL` already
-- plays for payments) and, when the mistake needs a replacement row with the right figures, that replacement
-- is a NEW row referencing the corrected one via `supersedes_refund_id` — never an edit in place.
CREATE TABLE IF NOT EXISTS refunds (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  order_id              CHAR(36)      NOT NULL,
  -- Denormalized, exactly like payments.retailer_id — never trusted from the client, always copied from the
  -- locked order row at write time, purely so a refund stays queryable by retailer without a join.
  retailer_id           CHAR(36)      NOT NULL,
  -- Nullable: an order could in principle carry more than one issued credit note; this records which one
  -- this specific payout is answering, for the admin screen's traceability, not for amount validation (see
  -- above). NULL only if the linkage genuinely cannot be determined at write time — RefundService always
  -- populates it when exactly one ISSUED credit note exists on the order, and requires the caller to specify
  -- it explicitly when more than one does.
  credit_note_id        CHAR(36)      NULL,
  amount                DECIMAL(14,2) NOT NULL,
  payout_date           DATE          NOT NULL,
  method                ENUM('CASH', 'BANK_TRANSFER') NOT NULL,
  -- The identifier of the ACTUAL external payout: the bank transaction reference (UTR) for BANK_TRANSFER,
  -- the cash-voucher number for CASH. REQUIRED for both (owner, 2026-09-26) — SADMS never generates a
  -- substitute, because a generated number would look like proof of a payout it cannot verify. Stored
  -- NORMALIZED by RefundService (trimmed, internal whitespace collapsed to one space, upper-cased), so
  -- " utr 123 " and "UTR 123" are the same payout.
  reference              VARCHAR(120)  NOT NULL,
  notes                  VARCHAR(500)  NULL,
  -- Who actually recorded this row, and when — never the payout date itself, which is when the money moved,
  -- possibly days before someone got round to entering it.
  recorded_by_id         CHAR(36)      NOT NULL,
  recorded_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key        VARCHAR(64)   NULL,
  -- sha256 of the normalized request (order, amount, payout date, method, reference, notes, credit note).
  -- A replay with the same key and the same fingerprint returns the original row; the same key with a
  -- different payload, or on a different order, is refused.
  request_fingerprint    CHAR(64)      NOT NULL,
  -- Correction trail — see the long comment above. All three NULL on an ordinary, uncorrected row.
  corrected_at            DATETIME(3)   NULL,
  corrected_by_id         CHAR(36)      NULL,
  correction_reason       VARCHAR(500)  NULL,
  -- Set ONLY on a replacement row created by RefundService::correctRefund() with a replacement supplied;
  -- points at the mistaken row it replaces. A void-only correction (no replacement) leaves this NULL on
  -- every row — nothing new is written for a pure void.
  supersedes_refund_id    CHAR(36)      NULL,
  created_at              DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  -- The reference while this row COUNTS (not corrected), NULL once corrected. The unique key below therefore
  -- allows exactly one counted record per real payout per tenant — across ALL orders, enforced by the
  -- database itself (two different orders take two different order locks, so an application-level check
  -- alone could not stop a concurrent double entry). A correction marks the old row corrected FIRST, which
  -- frees the reference for its replacement row — correcting a payout never needs a new reference.
  active_reference        VARCHAR(120)  AS (IF(corrected_at IS NULL, reference, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_refunds_active_payout (tenant_id, method, active_reference),
  -- Idempotent replay, same pattern as payments.idempotency_key: unique per tenant, nullable (a corrected
  -- replacement row created server-side without a fresh client key would otherwise collide with NULL=NULL
  -- comparisons never matching in MySQL/MariaDB — which is exactly the desired behavior, so this is safe).
  UNIQUE KEY uq_refunds_idempotency (tenant_id, idempotency_key),
  KEY ix_refunds_order (tenant_id, order_id, corrected_at),
  KEY ix_refunds_retailer (tenant_id, retailer_id),
  KEY ix_refunds_credit_note (credit_note_id),
  KEY ix_refunds_supersedes (supersedes_refund_id),
  CONSTRAINT fk_refunds_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_refunds_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_refunds_retailer FOREIGN KEY (retailer_id) REFERENCES retailers (id),
  CONSTRAINT fk_refunds_credit_note FOREIGN KEY (credit_note_id) REFERENCES credit_notes (id),
  CONSTRAINT fk_refunds_recorded_by FOREIGN KEY (recorded_by_id) REFERENCES users (id),
  CONSTRAINT fk_refunds_corrected_by FOREIGN KEY (corrected_by_id) REFERENCES users (id),
  CONSTRAINT fk_refunds_supersedes FOREIGN KEY (supersedes_refund_id) REFERENCES refunds (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
