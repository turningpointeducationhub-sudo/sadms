-- Vehicle Planning Phase 7E2C — Vehicle Plan Item Snapshot: Data Foundation.
--
-- Purely additive: one brand-new table, zero ALTER against vehicle_plan_orders,
-- vehicle_plans, orders, order_items, or any other existing table. No
-- historical row anywhere is touched or backfilled by running this file —
-- see the Phase 7E2C pre-implementation audit (docs/, this turn's own audit
-- report) for why "no rows yet" is itself the correct, honest state for
-- every vehicle_plan_orders membership that predates this phase: every one
-- of them was created before re-planning existed, so its own original
-- order_items.quantity/weight_kg/volume_ltr IS what was assigned to that
-- trip — see the read-consumer fallback contract documented on
-- VehiclePlanService::addOrderToPlan()'s own snapshotOrderItems() docblock.
--
-- ---------------------------------------------------------------------
-- Purpose
-- ---------------------------------------------------------------------
--
-- vehicle_plan_orders already snapshots geo/retailer identity (route/area/
-- retailer name+code — 2026_09_08_vehicle_plan_orders_stop_id.sql) but has
-- never snapshotted QUANTITY, because until Phase 7E3 (re-planning, not
-- built yet) an order could only ever be planned once. This table exists so
-- a future re-plan can freeze "what was actually assigned to THIS trip" at
-- add-time, independent of the order's own GLOBAL remaining quantity, which
-- keeps moving as later trips/closures happen. No write path writes
-- multiple rows for the same order_item across DIFFERENT plans yet — that
-- requires Phase 7E3's own eligibility extension, not built here — so
-- today this table receives exactly one full-quantity row set per
-- membership, the same proven no-op the Phase 7E2C audit's own section 16
-- documents.
--
-- ---------------------------------------------------------------------
-- Column design
-- ---------------------------------------------------------------------
--
-- planned_qty/planned_weight_kg/planned_volume_ltr are captured ONCE, at
-- vehicle_plan_orders insert/reactivation time, inside the same transaction
-- (VehiclePlanService::addOrderToPlan()) — never recomputed afterward, not
-- after delivery, not after closure, not after plan completion. This
-- mirrors vehicle_plans.completion_snapshot's own established "freeze a
-- fact at the moment it happens" precedent in this codebase.
--
-- Only order_items with a POSITIVE remaining quantity at snapshot time get
-- a row — an item with nothing left gets no row at all, never a
-- planned_qty=0 row (audit section 12). Under today's eligibility
-- (APPROVED/PACKED only, unmodified by this migration) this omits nothing
-- real: every order_item on a still-unplanned order has remainingQty equal
-- to its full ordered quantity, always positive.
--
-- planned_weight_kg/planned_volume_ltr reuse the exact proportional
-- formula already implemented and tested in RemainingQuantityService
-- (Phase 7E2A/B): plannedX = order_items.X × plannedQty / order_items.quantity,
-- rounded once at 3dp (Money::WEIGHT_SCALE), matching order_items'
-- own DECIMAL(14,3) columns exactly.
--
-- No product_id/product_name/sku/unit_code snapshot — order_items itself
-- already immutably snapshots product identity (confirmed: no code path
-- anywhere ever issues DELETE/UPDATE against order_items' product-identity
-- columns), so a plain order_item_id FK is sufficient; duplicating that
-- data here would be unaudited scope creep.
--
-- ---------------------------------------------------------------------
-- Constraints
-- ---------------------------------------------------------------------
--
-- chk_vpoi_qty_positive enforces planned_qty > 0 (never a zero-quantity
-- row — see above). chk_vpoi_weight_non_negative/chk_vpoi_volume_non_negative
-- are >= 0 rather than > 0 — a genuinely zero-weight/zero-volume line is a
-- real (if unusual) possibility on the order itself (order_items.weight_kg/
-- volume_ltr both default to 0.000 and carry no positivity CHECK of their
-- own), so this table must not be stricter than the source column it
-- mirrors.
--
-- UNIQUE(vehicle_plan_order_id, order_item_id) is both the natural business
-- key (one snapshot row per item per membership) and the race-safe retry
-- guard: a repeat addOrderToPlan() call for an already-active membership
-- already short-circuits before ever reaching a snapshot write (see
-- addOrderToPlan()'s own existing no-op branch), and the write path itself
-- checks for existing snapshot rows before writing — this UNIQUE key is the
-- database-level backstop behind that application-level check, the same
-- division of responsibility uq_pdc_idempotency provides for
-- partial_delivery_closures.
--
-- ---------------------------------------------------------------------
-- Foreign keys
-- ---------------------------------------------------------------------
--
-- Every FK below is a plain RESTRICT (no ON DELETE clause) — verified via a
-- full grep of src/ for any hard DELETE against tenants/vehicle_plans/
-- vehicle_plan_orders/orders/order_items: none exists anywhere in
-- application code (vehicle_plan_orders' OWN FK to vehicle_plans is
-- ON DELETE CASCADE, but nothing ever triggers it — see the Phase 7E2C
-- audit section 9). A snapshot row is an audit fact — "what was assigned to
-- this specific historical trip" — and must never silently vanish via a
-- parent-row cascade, the same reasoning delivery_event_items/
-- partial_delivery_closures already established for themselves.
--
-- Idempotent as a whole: CREATE TABLE IF NOT EXISTS is a clean no-op on a
-- database that already has this table.

CREATE TABLE IF NOT EXISTS vehicle_plan_order_items (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_order_id  CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NOT NULL,
  order_item_id          CHAR(36)      NOT NULL,
  planned_qty            DECIMAL(14,3) NOT NULL,
  planned_weight_kg      DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  planned_volume_ltr     DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_vpoi_membership_item (vehicle_plan_order_id, order_item_id),
  KEY ix_vpoi_tenant_order_item (tenant_id, order_item_id),
  KEY ix_vpoi_plan (vehicle_plan_id),
  KEY ix_vpoi_order (order_id),
  CONSTRAINT fk_vpoi_tenant      FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_vpoi_membership  FOREIGN KEY (vehicle_plan_order_id) REFERENCES vehicle_plan_orders (id),
  CONSTRAINT fk_vpoi_plan        FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id),
  CONSTRAINT fk_vpoi_order       FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_vpoi_order_item  FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT chk_vpoi_qty_positive CHECK (planned_qty > 0),
  CONSTRAINT chk_vpoi_weight_non_negative CHECK (planned_weight_kg >= 0),
  CONSTRAINT chk_vpoi_volume_non_negative CHECK (planned_volume_ltr >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
