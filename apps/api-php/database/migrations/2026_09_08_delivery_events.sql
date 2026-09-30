-- Vehicle Planning Phase 6A — Delivery Execution Foundation.
--
-- Additive, append-only event log. This table records what a Driver
-- reports happened at a stop/order — it is deliberately NOT a second
-- source of truth for an order's current status. orders.status (via the
-- existing, unmodified OrderService::transition()) stays the one
-- authoritative status; this table is the supporting evidence/audit trail
-- (Arrived/Failed/Skipped have no orders.status analog at all, and even
-- Delivered's history is richer here than the single orders.delivered_at
-- column — who recorded it, from what device/location, with what notes).
--
-- No write endpoint exists yet (Phase 6A is foundation-only) — this
-- migration and the read-only DTO extensions built on top of it are safe
-- to ship with zero behavioral change, since nothing writes to this table
-- until Phase 6B.
--
-- ---------------------------------------------------------------------
-- Uniqueness design (both are plain composite UNIQUE KEYs, deliberately
-- NOT generated/virtual columns or partial indexes):
--
-- 1. "Arrived must be once-per-stop, even across different idempotency
--    keys." A generated/virtual-column functional-uniqueness trick was
--    evaluated and rejected — this table carries an ON DELETE CASCADE FK
--    (fk_delivery_events_stop), which is the exact MariaDB restriction
--    already discovered in Phase 1 (vehicle_plan_orders.active_order_id)
--    and re-confirmed in Phase 5E (godowns.is_default): MariaDB forbids
--    ANY generated/virtual column on a table with an ON DELETE CASCADE/
--    SET NULL foreign key. MariaDB/MySQL also has no partial/filtered
--    unique index. Instead, `stop_arrival_flag` is a plain nullable
--    column set to 1 ONLY on an ARRIVED row (NULL on every other row).
--    UNIQUE(vehicle_plan_stop_id, stop_arrival_flag) then only actually
--    constrains ARRIVED rows — SQL's own "NULL is never equal to NULL"
--    unique-index semantics let unlimited non-ARRIVED rows share a stop
--    without colliding, the identical idiom already relied on by
--    vehicle_plan_orders.chk_vpo_active_assignment's sibling design. The
--    accompanying CHECK constraint keeps `stop_arrival_flag` and
--    `event_type`/`order_id` from ever drifting out of shape with each
--    other — CHECK constraints are NOT part of the generated-column
--    restriction above (chk_vpo_active_assignment already proves CHECK
--    constraints work fine alongside an ON DELETE CASCADE FK on this
--    exact production MariaDB version).
--
-- 2. Request-level idempotency: UNIQUE(tenant_id, idempotency_key). A
--    client-generated UUID accompanies every deliberate action; a retry
--    of the same logical request reuses the same key (the future
--    write-endpoint code re-fetches and returns the existing row rather
--    than inserting a duplicate — this UNIQUE KEY is the race-safe
--    backstop under concurrent retries, not merely an application-level
--    check-then-insert). request_fingerprint (a hash of the normalized
--    payload) lets that future code tell "an identical retry" apart from
--    "a different request that accidentally reused a key" without
--    storing the raw payload a second time.
--
-- No historical backfill: every existing DISPATCHED/COMPLETED plan and
-- every existing order simply has zero rows here until Phase 6B ships,
-- and reads must treat that as "no delivery activity yet", never an error
-- (see DriverPortalService/VehiclePlanService read-only extensions).

CREATE TABLE IF NOT EXISTS delivery_events (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  vehicle_plan_stop_id   CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NULL,
  event_type             ENUM('ARRIVED', 'DELIVERED', 'FAILED', 'SKIPPED') NOT NULL,
  -- 1 only when event_type = 'ARRIVED', NULL otherwise — see uniqueness note above.
  stop_arrival_flag      TINYINT(1)    NULL,
  recorded_by_driver_id  CHAR(36)      NOT NULL,
  recorded_by_user_id    CHAR(36)      NOT NULL,
  idempotency_key        CHAR(36)      NOT NULL,
  request_fingerprint    CHAR(64)      NOT NULL,
  recipient_name         VARCHAR(160)  NULL,
  recipient_phone        VARCHAR(15)   NULL,
  notes                  VARCHAR(500)  NULL,
  failure_reason         VARCHAR(50)   NULL,
  latitude               DECIMAL(10,7) NULL,
  longitude              DECIMAL(10,7) NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_events_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_delivery_events_stop_arrival (vehicle_plan_stop_id, stop_arrival_flag),
  KEY ix_delivery_events_plan (vehicle_plan_id, created_at),
  KEY ix_delivery_events_order (order_id, created_at),
  KEY ix_delivery_events_stop (vehicle_plan_stop_id, created_at),
  -- Mirrors the identical, already-established CASCADE shape
  -- vehicle_plan_orders/vehicle_plan_stops already use against these same
  -- two parent tables. vehicle_plans/vehicle_plan_stops rows are never
  -- hard-deleted anywhere in this codebase (soft-cancel only) — this is
  -- dormant referential-integrity hygiene mirroring an existing pattern,
  -- not a new live risk of losing delivery history.
  CONSTRAINT fk_delivery_events_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_events_plan   FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_events_stop   FOREIGN KEY (vehicle_plan_stop_id) REFERENCES vehicle_plan_stops (id) ON DELETE CASCADE,
  -- Orders/drivers/users are never hard-deleted in this codebase either,
  -- but deliberately left as plain (RESTRICT-default) FKs rather than
  -- CASCADE/SET NULL — losing a delivery event's "which order"/"which
  -- driver" attribution would be the actually-destructive outcome here,
  -- so the non-destructive default (block the delete) is the correct
  -- choice for these three, matching fk_vpo_order's own existing shape.
  CONSTRAINT fk_delivery_events_order  FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_delivery_events_driver FOREIGN KEY (recorded_by_driver_id) REFERENCES drivers (id),
  CONSTRAINT fk_delivery_events_user   FOREIGN KEY (recorded_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_delivery_events_type_shape CHECK (
    (event_type = 'ARRIVED' AND order_id IS NULL AND stop_arrival_flag = 1)
    OR
    (event_type <> 'ARRIVED' AND order_id IS NOT NULL AND stop_arrival_flag IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
