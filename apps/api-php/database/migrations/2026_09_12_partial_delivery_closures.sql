-- Vehicle Planning Phase 7E1 — Partial Delivery Closure: Data Foundation.
--
-- Purely additive: one brand-new table, zero ALTER against orders,
-- order_items, delivery_events, delivery_event_items, vehicle_plans,
-- pod_evidence, or any other existing table. No historical row anywhere is
-- touched or backfilled by running this file — see the Phase 7E1
-- pre-implementation audit for why "no rows yet" is itself the correct,
-- honest state for every order that predates this phase.
--
-- This migration implements ONLY the schema for the Admin "permanently
-- close remaining quantity" concept approved in the Phase 7E
-- pre-implementation audit (section 4 — Option B: a dedicated table, NOT
-- delivery_event_items.closed_qty, which was explicitly ruled out because
-- delivery_event_items is attempt-scoped — driver/plan/stop required — and
-- its return_status CHECK ties 1:1 to rejected_qty, neither of which can
-- honestly represent an Admin-only commercial decision with no physical
-- attempt behind it). No write path exists yet: nothing in this phase (7E1)
-- ever inserts a row here — that is Phase 7E4. This table exists only so a
-- future write endpoint has somewhere additive to write to, the same
-- foundation-only relationship the original Phase 7B migration
-- (2026_09_10_partial_delivery_foundation.sql) had to delivery_event_items
-- before Phase 7C's write path existed.
--
-- ---------------------------------------------------------------------
-- Column design
-- ---------------------------------------------------------------------
--
-- qty is the quantity being permanently closed (will not be redelivered),
-- NOT a running total — same "one row per event" accounting style
-- delivery_event_items already established. remaining_before/remaining_after
-- are captured at write time (Phase 7E4, under an order-row lock) so a
-- historical closure's effect on remaining quantity is legible without
-- having to replay every delivery_event_items/partial_delivery_closures row
-- that existed before it — the same reasoning
-- vehicle_plans.completion_snapshot already applies to plan completion.
--
-- source_vehicle_plan_id / source_delivery_event_id /
-- source_delivery_event_item_id are ALL NULLABLE and independent of each
-- other — a closure may reference the vehicle plan/attempt it followed from
-- (e.g. "closed because attempt on plan X rejected this"), but is not
-- required to (Admin may close a remainder with no specific attempt behind
-- it, e.g. cleaning up a very old shortfall). None of the three is unique
-- or required; Phase 7G's future credit-note linkage
-- (credit_note_items.delivery_event_item_id already exists, nullable, from
-- Phase 7B) will additively gain its own nullable FK to THIS table once
-- credit notes are built — not modeled here.
--
-- idempotency_key/request_fingerprint are CHAR(36)/CHAR(64), matching
-- delivery_events' own existing columns of the same name/purpose exactly
-- (Vehicle Planning Phase 6A) — the same request-idempotency contract
-- Phase 7E4's write endpoint will implement, reusing
-- DriverPortalService's own established buildFingerprint()/
-- findIdempotentEvent() pattern rather than inventing a second one.
--
-- Reversal is modeled as three nullable lifecycle columns on the SAME row
-- (reversed_at/reversed_by_user_id/reversal_reason) per the Phase 7E1
-- approved design — NOT a second table, and NOT an UPDATE of qty/
-- order_item_id/reason, which never change after insert. This mirrors
-- credit_notes.status's own single-row-lifecycle shape rather than
-- introducing a second, parallel ledger table for what is fundamentally
-- one closure event's own one-time correction.
--
-- ---------------------------------------------------------------------
-- Constraints
-- ---------------------------------------------------------------------
--
-- chk_pdc_qty_positive / chk_pdc_remaining_non_negative /
-- chk_pdc_remaining_decreases enforce the three cheap, row-local
-- invariants a CHECK constraint can actually express. Cumulative
-- correctness ACROSS rows (closed + delivered never exceeding
-- order_items.quantity for a given order_item_id) cannot be expressed as a
-- table CHECK (MySQL/MariaDB CHECK constraints cannot reference other
-- rows) and is deliberately left to application logic in Phase 7E4,
-- executed under the same order-row lock OrderService::transition() and
-- DriverPortalService::writeQuantityAwareDelivery() already use today —
-- exactly the same division of responsibility the original
-- delivery_event_items migration already established for its own
-- cross-attempt cumulative check.
--
-- chk_pdc_reversal_pairing keeps reversed_at/reversed_by_user_id/
-- reversal_reason from ever drifting out of shape with each other at the
-- database level, mirroring chk_delivery_events_photo_exception_reason's
-- own existing role on delivery_events (Phase 6E3A).
--
-- UNIQUE(tenant_id, idempotency_key) is the same race-safe idempotency
-- backstop uq_delivery_events_idempotency already provides for
-- delivery_events — the future write endpoint's real defense against a
-- double-submit under concurrency, not merely an application-level
-- check-then-insert.
--
-- ---------------------------------------------------------------------
-- Foreign keys
-- ---------------------------------------------------------------------
--
-- Every FK below is a plain (RESTRICT-default) FK — no ON DELETE CASCADE
-- or SET NULL anywhere, matching delivery_event_items' own FKs exactly:
-- "a partial-delivery record is an audit fact and must never silently
-- vanish via a parent-row cascade." A closure row is exactly that kind of
-- fact, and its source_* references are historical pointers, not
-- ownership — losing "which plan/event this closure followed from" would
-- be the actually-destructive outcome, so the non-destructive default
-- (block the delete) is correct here too.
--
-- Idempotent as a whole: CREATE TABLE IF NOT EXISTS is a clean no-op on a
-- database that already has this table — no per-column ALTER dance is
-- needed since every column here belongs to one brand-new table, the same
-- reasoning the original Phase 7B foundation migration documents for
-- itself.

CREATE TABLE IF NOT EXISTS partial_delivery_closures (
  id                             CHAR(36)      NOT NULL,
  tenant_id                      CHAR(36)      NOT NULL,
  order_id                       CHAR(36)      NOT NULL,
  order_item_id                  CHAR(36)      NOT NULL,
  qty                            DECIMAL(14,3) NOT NULL,
  reason                         VARCHAR(500)  NOT NULL,
  source_vehicle_plan_id         CHAR(36)      NULL,
  source_delivery_event_id       CHAR(36)      NULL,
  source_delivery_event_item_id  CHAR(36)      NULL,
  actor_user_id                  CHAR(36)      NOT NULL,
  remaining_before               DECIMAL(14,3) NOT NULL,
  remaining_after                DECIMAL(14,3) NOT NULL,
  idempotency_key                CHAR(36)      NOT NULL,
  request_fingerprint            CHAR(64)      NOT NULL,
  reversed_at                    DATETIME(3)   NULL,
  reversed_by_user_id            CHAR(36)      NULL,
  reversal_reason                VARCHAR(500)  NULL,
  created_at                     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_pdc_idempotency (tenant_id, idempotency_key),
  KEY ix_pdc_tenant_order_item (tenant_id, order_item_id),
  KEY ix_pdc_tenant_order (tenant_id, order_id, created_at),
  KEY ix_pdc_source_plan (source_vehicle_plan_id),
  KEY ix_pdc_source_event (source_delivery_event_id),
  KEY ix_pdc_source_event_item (source_delivery_event_item_id),
  KEY ix_pdc_tenant_reversed (tenant_id, reversed_at),
  CONSTRAINT fk_pdc_tenant           FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_pdc_order            FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_pdc_order_item       FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_pdc_source_plan       FOREIGN KEY (source_vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_pdc_source_event      FOREIGN KEY (source_delivery_event_id) REFERENCES delivery_events (id),
  CONSTRAINT fk_pdc_source_event_item FOREIGN KEY (source_delivery_event_item_id) REFERENCES delivery_event_items (id),
  CONSTRAINT fk_pdc_actor            FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT fk_pdc_reversed_by      FOREIGN KEY (reversed_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_pdc_qty_positive CHECK (qty > 0),
  CONSTRAINT chk_pdc_remaining_non_negative CHECK (remaining_before >= 0 AND remaining_after >= 0),
  CONSTRAINT chk_pdc_remaining_decreases CHECK (remaining_after <= remaining_before),
  CONSTRAINT chk_pdc_reversal_pairing CHECK (
    (reversed_at IS NULL AND reversed_by_user_id IS NULL AND reversal_reason IS NULL)
    OR
    (reversed_at IS NOT NULL AND reversed_by_user_id IS NOT NULL AND reversal_reason IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
