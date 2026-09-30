-- Vehicle Planning Phase 7F1 — Physical Stock Return / Reconsumption:
-- Data Foundation.
--
-- Purely additive: two brand-new tables. Zero ALTER against orders,
-- order_items, delivery_events, delivery_event_items, vehicle_plans,
-- vehicle_plan_orders, products, stock_movements, or any other existing
-- table. delivery_event_items.return_status/rejected_qty are completely
-- untouched by this migration — they remain exactly the
-- NONE/PENDING_RETURN/RETURN_CONFIRMED/WRITTEN_OFF roll-up/display cache
-- the 2026_09_10 migration already established; this file does not alter
-- their meaning, only adds the two tables that become the AUTHORITATIVE
-- quantity ledgers going forward (see the Phase 7F reconsumption-
-- allocation audit for the full reasoning). No write path exists yet:
-- nothing in this phase (7F1) ever inserts a row into either table —
-- these tables exist only so a future write endpoint (7F2) has somewhere
-- additive to write to, the exact same foundation-only relationship the
-- original Phase 7B (delivery_event_items) and Phase 7E1
-- (partial_delivery_closures) migrations already established before
-- their own write paths existed.
--
-- ---------------------------------------------------------------------
-- delivery_rejection_returns
-- ---------------------------------------------------------------------
--
-- One row per physical-return-or-write-off TRANSACTION against one
-- specific delivery_event_item (never an order_item-level aggregate —
-- the Phase 7F reconsumption-allocation audit's own §9/§18 traces prove
-- event-item-level granularity is what the existing return_status CHECK
-- already assumes, and is required for correct traceability). Multiple
-- rows may reference the SAME delivery_event_item_id over time — a
-- rejected_qty of 4 may be resolved via 1.5 RESTOCK today and 2.5
-- RESTOCK tomorrow, or via a RESTOCK/WRITTEN_OFF mix — append-only,
-- exactly like delivery_event_items itself is append-only per attempt.
--
-- returned_qty is the quantity THIS transaction resolves, not a running
-- total — the same "one row per event, aggregate via SUM at read time"
-- style delivery_event_items and partial_delivery_closures both already
-- established. pending_before/pending_after are captured at write time
-- (future 7F2, under the same order-row lock DeliveryReconciliationService::
-- closeRemaining() already uses) so a historical return's effect on
-- pending-return quantity is legible without replaying every prior
-- delivery_rejection_returns row — the same reasoning
-- partial_delivery_closures.remaining_before/remaining_after already
-- established for permanent closure.
--
-- disposition is RESTOCK (increases products.stock_qty, future 7F2) or
-- WRITTEN_OFF (records the physical/financial resolution with zero stock
-- movement — goods damaged/lost before returning). No MIXED value: a
-- delivery_event_item resolved partly RESTOCK and partly WRITTEN_OFF is
-- represented by two separate rows, never by a single ambiguous
-- disposition value on one row (Phase 7F reconsumption-allocation audit
-- §20-21 — delivery_event_items.return_status stays a best-effort,
-- non-authoritative roll-up for exactly this reason: it cannot represent
-- a mixed outcome, and this table is what actually can).
--
-- idempotency_key/request_fingerprint are CHAR(36)/CHAR(64), matching
-- partial_delivery_closures' own columns of the same name/purpose
-- exactly. UNIQUE(tenant_id, idempotency_key, delivery_event_item_id) —
-- NOT a bare UNIQUE(tenant_id, idempotency_key) — reuses the exact
-- Phase 7E4 FINAL composite-unique idempotency model (one literal
-- client-supplied key stored unchanged across every row one logical
-- multi-item request writes, direct WHERE tenant_id=?/idempotency_key=?
-- lookup finds every row of that request regardless of which items the
-- current retry attempt mentions) rather than repeating the Option-C
-- mistake that model was built specifically to replace. This assumes one
-- delivery_event_item appears at most once within a single logical
-- return request — a different physical receipt against the same
-- rejection event later uses its own new request key, never a derived
-- one.
--
-- reversed_at/reversed_by_user_id/reversal_reason mirror
-- partial_delivery_closures' own reversal lifecycle columns exactly (not
-- a second table) — no reversal write path exists yet (future scope,
-- explicitly deferred by both prior 7F audits), but the Phase 7F
-- reconsumption-allocation audit's own §24 invariant ("a return fact may
-- be reversed only if nothing has yet been reconsumed from it") depends
-- on these columns already existing, at zero cost, exactly like
-- partial_delivery_closures shipped its own reversal columns in 7E1
-- before 7E4/7E5 ever built a reversal endpoint.
--
-- ---------------------------------------------------------------------
-- delivery_return_reconsumptions
-- ---------------------------------------------------------------------
--
-- One row per (return fact, amount allocated to one REPLAN dispatch)
-- pair — the append-only allocation ledger the Phase 7F reconsumption-
-- allocation audit proved necessary (a mutable consumed_qty column on
-- delivery_rejection_returns was explicitly evaluated and rejected:
-- it loses per-dispatch audit granularity and breaks this codebase's
-- own consistent append-only-fact convention). qty is deliberately NOT
-- constrained to any single return fact's own returned_qty at the
-- schema level (MySQL/MariaDB CHECK constraints cannot reference other
-- rows) — the cross-row invariants (SUM(active qty) <= returned_qty per
-- return fact; SUM(active qty) <= vehicle_plan_order_items.planned_qty
-- per membership/item) are documented here but deliberately left to
-- future 7F2 application logic, executed under the same locked
-- transaction VehiclePlanService::attemptDispatch() already uses today —
-- exactly the same division of responsibility delivery_event_items' own
-- cross-attempt cumulative check already established.
--
-- stock_movement_id is NOT NULL here (unlike delivery_rejection_returns'
-- own nullable column) — a reconsumption row only ever exists because a
-- real stock-OUT movement occurred at that REPLAN dispatch; there is no
-- WRITTEN_OFF-equivalent state for the consuming side (both RESTOCK- and
-- WRITTEN_OFF-derived resolved quantity require an identical fresh
-- deduction when later redispatched — Phase 7F reconsumption-allocation
-- audit §13/§19/§41).
--
-- No idempotency_key/request_fingerprint on this table (deliberately,
-- per the reconsumption-allocation audit §14/§27): it is never an
-- independently-retried client request — it is an internal side effect
-- of attemptDispatch()'s own already-idempotent transaction (the
-- existing vehicle_plans row lock + status guard), so it inherits that
-- atomicity/retry-safety for free.
--
-- No UNIQUE(delivery_rejection_return_id) and no
-- UNIQUE(vehicle_plan_order_id, order_item_id) — either would break
-- partial allocation (one return fact may fund several future replans;
-- one membership/item may draw from several return facts), per the
-- reconsumption-allocation audit §15.
--
-- ---------------------------------------------------------------------
-- Foreign keys
-- ---------------------------------------------------------------------
--
-- Every FK below is a plain (RESTRICT-default) FK — no ON DELETE CASCADE
-- or SET NULL anywhere, matching delivery_event_items'/
-- partial_delivery_closures' own FKs exactly: these are audit facts and
-- must never silently vanish via a parent-row cascade.
--
-- Idempotent as a whole: CREATE TABLE IF NOT EXISTS is a clean no-op on
-- a database that already has these tables — no per-column ALTER dance
-- is needed since every column here belongs to two brand-new tables, the
-- same reasoning every prior purely-additive foundation migration in
-- this project already documents for itself.

CREATE TABLE IF NOT EXISTS delivery_rejection_returns (
  id                       CHAR(36)      NOT NULL,
  tenant_id                CHAR(36)      NOT NULL,
  order_id                 CHAR(36)      NOT NULL,
  order_item_id            CHAR(36)      NOT NULL,
  delivery_event_item_id   CHAR(36)      NOT NULL,
  product_id               CHAR(36)      NOT NULL,
  returned_qty             DECIMAL(14,3) NOT NULL,
  disposition              ENUM('RESTOCK', 'WRITTEN_OFF') NOT NULL,
  reason                   VARCHAR(500)  NOT NULL,
  actor_user_id            CHAR(36)      NOT NULL,
  stock_movement_id        CHAR(36)      NULL,
  pending_before           DECIMAL(14,3) NOT NULL,
  pending_after            DECIMAL(14,3) NOT NULL,
  idempotency_key          CHAR(36)      NOT NULL,
  request_fingerprint      CHAR(64)      NOT NULL,
  reversed_at              DATETIME(3)   NULL,
  reversed_by_user_id      CHAR(36)      NULL,
  reversal_reason          VARCHAR(500)  NULL,
  created_at               DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  -- Phase 7E4 FINAL composite-unique idempotency model, reused verbatim.
  UNIQUE KEY uq_drr_idempotency (tenant_id, idempotency_key, delivery_event_item_id),
  -- Backs forOrder()'s own batched per-order history read (mirrors
  -- partial_delivery_closures.ix_pdc_tenant_order exactly).
  KEY ix_drr_tenant_order (tenant_id, order_id, created_at),
  -- Backs the future 7F2 per-order-item eligibility/aggregate read.
  KEY ix_drr_tenant_order_item (tenant_id, order_item_id, created_at),
  -- Backs BOTH this migration's own authoritative pending-return formula
  -- (Phase 7F1 read model) and the future 7F2 "how much resolved-and-
  -- unconsumed supply exists for this rejection event" lookup — the
  -- single hottest read path this table will ever serve.
  KEY ix_drr_tenant_event_item (tenant_id, delivery_event_item_id, created_at),
  CONSTRAINT fk_drr_tenant              FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_drr_order               FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_drr_order_item          FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_drr_event_item          FOREIGN KEY (delivery_event_item_id) REFERENCES delivery_event_items (id),
  CONSTRAINT fk_drr_product             FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_drr_actor               FOREIGN KEY (actor_user_id) REFERENCES users (id),
  CONSTRAINT fk_drr_stock_movement      FOREIGN KEY (stock_movement_id) REFERENCES stock_movements (id),
  CONSTRAINT fk_drr_reversed_by         FOREIGN KEY (reversed_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_drr_returned_qty_positive CHECK (returned_qty > 0),
  CONSTRAINT chk_drr_pending_non_negative CHECK (pending_before >= 0 AND pending_after >= 0),
  CONSTRAINT chk_drr_pending_decreases CHECK (pending_after <= pending_before),
  CONSTRAINT chk_drr_reversal_pairing CHECK (
    (reversed_at IS NULL AND reversed_by_user_id IS NULL AND reversal_reason IS NULL)
    OR
    (reversed_at IS NOT NULL AND reversed_by_user_id IS NOT NULL AND reversal_reason IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_return_reconsumptions (
  id                             CHAR(36)      NOT NULL,
  tenant_id                      CHAR(36)      NOT NULL,
  delivery_rejection_return_id   CHAR(36)      NOT NULL,
  order_id                       CHAR(36)      NOT NULL,
  order_item_id                  CHAR(36)      NOT NULL,
  vehicle_plan_id                CHAR(36)      NOT NULL,
  vehicle_plan_order_id          CHAR(36)      NOT NULL,
  qty                            DECIMAL(14,3) NOT NULL,
  stock_movement_id              CHAR(36)      NOT NULL,
  reversed_at                    DATETIME(3)   NULL,
  reversed_by_user_id            CHAR(36)      NULL,
  reversal_reason                VARCHAR(500)  NULL,
  created_at                     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  -- The hottest future read: "how much of THIS return fact has already
  -- been reconsumed" — SUM(qty) WHERE delivery_rejection_return_id=? AND
  -- reversed_at IS NULL. Also the FK-support index for
  -- delivery_rejection_return_id (its leftmost column).
  KEY ix_drc_tenant_return (tenant_id, delivery_rejection_return_id, reversed_at),
  -- Backs the future 7F2 "SUM(qty) already allocated against this
  -- membership/item, must not exceed planned_qty" invariant check.
  KEY ix_drc_tenant_membership_item (tenant_id, vehicle_plan_order_id, order_item_id, reversed_at),
  -- Backs a per-order reconsumption/dispatch audit history read.
  KEY ix_drc_tenant_order (tenant_id, order_id, created_at),
  CONSTRAINT fk_drc_tenant           FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_drc_return           FOREIGN KEY (delivery_rejection_return_id) REFERENCES delivery_rejection_returns (id),
  CONSTRAINT fk_drc_order            FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_drc_order_item       FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_drc_vehicle_plan     FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_drc_vehicle_plan_order FOREIGN KEY (vehicle_plan_order_id) REFERENCES vehicle_plan_orders (id),
  CONSTRAINT fk_drc_stock_movement   FOREIGN KEY (stock_movement_id) REFERENCES stock_movements (id),
  CONSTRAINT fk_drc_reversed_by      FOREIGN KEY (reversed_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_drc_qty_positive CHECK (qty > 0),
  CONSTRAINT chk_drc_reversal_pairing CHECK (
    (reversed_at IS NULL AND reversed_by_user_id IS NULL AND reversal_reason IS NULL)
    OR
    (reversed_at IS NOT NULL AND reversed_by_user_id IS NOT NULL AND reversal_reason IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
