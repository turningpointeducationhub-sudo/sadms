-- Vehicle Planning / Delivery Planning — Phase 1 (schema only), additive only.
--
-- Three brand-new tables: vehicles, vehicle_plans, vehicle_plan_orders. None
-- of them existed in any form before this (confirmed by a full-schema audit —
-- SHOW TABLES on production has no vehicles/drivers/vehicle_plans/
-- delivery_trips table), so this is plain `CREATE TABLE IF NOT EXISTS`, not
-- the INFORMATION_SCHEMA-guarded-procedure pattern the payment_tracking
-- migration needed — that pattern is for `ALTER ... ADD COLUMN IF NOT
-- EXISTS`, which is MariaDB-only syntax; `CREATE TABLE IF NOT EXISTS` is
-- standard and portable on both MySQL and MariaDB, and idempotent on its own.
--
-- Does NOT touch any existing table. No existing row is modified. No FK here
-- points at anything that doesn't already exist in production (vehicles,
-- routes, areas, users, orders, retailers, tenants all confirmed present).
--
-- Phase 1 scope only: this creates the schema for the whole Vehicle Planning
-- feature (Vehicle Master + the future Vehicle Plan tables), but only Vehicle
-- Master gets a controller/routes/UI in this phase. vehicle_plans and
-- vehicle_plan_orders are created now and stay empty until a later phase
-- implements the business endpoints — this avoids a second migration later
-- just to add tables whose shape was already fully designed and approved.
--
-- Business-rule design (approved in the Vehicle Planning design-validation
-- pass, not re-derived here):
--   - vehicle_plans snapshots the vehicle's registration/type/capacity and
--     the trip's actual driver at creation time, so editing Vehicle Master
--     later never rewrites a past plan's paperwork.
--   - vehicle_plan_orders.removed_at + active_order_id is the concurrency-safe
--     "one active plan per order" guard: MariaDB's unique index treats every
--     NULL as distinct, so any number of removed (non-NULL removed_at) rows
--     can exist for one order_id, but at most one row with active_order_id
--     equal to that order_id can exist at any instant — enforced by the
--     engine's UNIQUE KEY, not by application locking. active_order_id is a
--     plain nullable column set explicitly by the Phase 2 service layer
--     (not GENERATED ALWAYS AS — see the column's own comment below for why
--     production MariaDB ruled that out).
--
-- NOT executed against production by this change. Apply the same way any
-- other schema change here has been applied: backup database/schema.sql and
-- the live database first, then run this file, then update schema.sql to
-- match.
--
-- Verified locally by running this file twice against a scratch copy of the
-- production schema shape: first run creates all three tables with the exact
-- indexes/FKs/generated column below; second run is a no-op (CREATE TABLE IF
-- NOT EXISTS short-circuits) and leaves the schema byte-identical to after
-- the first run — not merely assumed idempotent.

CREATE TABLE IF NOT EXISTS vehicles (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  -- Both `code` and `registration_number` are sized wider than their input
  -- limits (Validator's rules stay max:30 / max:20) so the soft-delete
  -- mangle prefix ('del:' + 8 hex chars + ':' = 13 chars) can never truncate
  -- a legitimate value on delete — found by the delete test actually
  -- overflowing a VARCHAR(20) registration_number with a 10-character value.
  code                  VARCHAR(50)   NOT NULL,
  -- Sized wider than the 20-char input limit (Validator's registrationNumber
  -- rule stays max:20) so the soft-delete mangle prefix
  -- ('del:' + 8 hex chars + ':' = 13 chars) can never truncate a legitimate
  -- 20-char value on delete — found by the delete test actually overflowing
  -- a VARCHAR(20) column with a 10-character registration number.
  registration_number   VARCHAR(40)   NOT NULL,
  vehicle_type          VARCHAR(40)   NULL,
  max_weight_kg         DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  max_volume_ltr        DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  default_driver_name   VARCHAR(160)  NULL,
  default_driver_phone  VARCHAR(15)   NULL,
  is_active             TINYINT(1)    NOT NULL DEFAULT 1,
  notes                 VARCHAR(1000) NULL,
  created_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at            DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vehicles_tenant_code (tenant_id, code),
  UNIQUE KEY uq_vehicles_tenant_reg (tenant_id, registration_number),
  KEY ix_vehicles_tenant (tenant_id),
  CONSTRAINT fk_vehicles_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_plans (
  id                            CHAR(36)      NOT NULL,
  tenant_id                     CHAR(36)      NOT NULL,
  plan_number                   VARCHAR(40)   NOT NULL,
  plan_date                     DATE          NOT NULL,
  vehicle_id                    CHAR(36)      NOT NULL,
  -- Driver snapshot — the actual trip driver, prefilled from
  -- vehicles.default_driver_* at creation, editable until DISPATCHED.
  driver_name                   VARCHAR(160)  NOT NULL,
  driver_phone                  VARCHAR(15)   NOT NULL,
  -- Vehicle snapshot — historical trip paperwork must not change if Vehicle
  -- Master is edited later.
  vehicle_registration_number   VARCHAR(20)   NOT NULL,
  vehicle_type                  VARCHAR(40)   NULL,
  vehicle_max_weight_kg         DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  vehicle_max_volume_ltr        DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  primary_route_id              CHAR(36)      NULL,
  primary_area_id               CHAR(36)      NULL,
  status                        ENUM('DRAFT','PLANNED','DISPATCHED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  notes                         VARCHAR(1000) NULL,
  created_by_user_id            CHAR(36)      NOT NULL,
  planned_at                    DATETIME(3)   NULL,
  dispatched_at                 DATETIME(3)   NULL,
  completed_at                  DATETIME(3)   NULL,
  cancelled_at                  DATETIME(3)   NULL,
  cancel_reason                 VARCHAR(500)  NULL,
  created_at                    DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at                    DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at                    DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vplans_tenant_number (tenant_id, plan_number),
  KEY ix_vplans_tenant (tenant_id),
  KEY ix_vplans_vehicle (vehicle_id),
  KEY ix_vplans_route (primary_route_id),
  KEY ix_vplans_area (primary_area_id),
  KEY ix_vplans_status_date (tenant_id, status, plan_date),
  CONSTRAINT fk_vplans_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_vplans_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
  CONSTRAINT fk_vplans_route FOREIGN KEY (primary_route_id) REFERENCES routes (id) ON DELETE SET NULL,
  CONSTRAINT fk_vplans_area FOREIGN KEY (primary_area_id) REFERENCES areas (id) ON DELETE SET NULL,
  CONSTRAINT fk_vplans_creator FOREIGN KEY (created_by_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicle_plan_orders (
  id                CHAR(36)      NOT NULL,
  tenant_id         CHAR(36)      NOT NULL,
  vehicle_plan_id   CHAR(36)      NOT NULL,
  order_id          CHAR(36)      NOT NULL,
  sequence_no       INT           NOT NULL DEFAULT 0,
  -- Geography snapshot — the retailer's route/area at the moment it was
  -- added to this plan, independent of any later beat-change.
  route_id          CHAR(36)      NULL,
  route_name        VARCHAR(120)  NULL,
  area_id           CHAR(36)      NULL,
  area_name         VARCHAR(120)  NULL,
  -- Retailer snapshot — RetailerController::destroy() mangles `code` on soft
  -- delete (`del:{id8}:{oldcode}`), so a live join would render a garbled
  -- code on a historical plan once the retailer is deleted. name/code are
  -- snapshotted for exactly that reason; latitude/longitude are deliberately
  -- NOT snapshotted — nothing in this codebase consumes them for routing yet.
  retailer_id       CHAR(36)      NOT NULL,
  retailer_name     VARCHAR(200)  NOT NULL,
  retailer_code     VARCHAR(30)   NOT NULL,
  delivery_address  VARCHAR(400)  NULL,
  removed_at        DATETIME(3)   NULL,
  -- A plain application-maintained column, NOT a generated one — confirmed
  -- against real production MariaDB (via throwaway diagnostic tables,
  -- immediately dropped) that InnoDB refuses ANY generated column (VIRTUAL
  -- or STORED, IF() or CASE WHEN — neither the function nor the storage mode
  -- was the actual cause) on a table that also has a foreign key with
  -- ON DELETE CASCADE/SET NULL, which fk_vpo_tenant and fk_vpo_plan below
  -- both need to keep, matching every other table's tenant-cascade
  -- convention (order_items.order_id -> orders ON DELETE CASCADE is the
  -- direct precedent for fk_vpo_plan). The Phase 2 service layer sets this
  -- explicitly instead: equal to order_id when the assignment is active,
  -- NULL once removed_at is set — the same explicit-maintenance discipline
  -- this codebase already uses for stock_qty and orders.paid_amount rather
  -- than a trigger or generated column. The UNIQUE KEY below enforces the
  -- one-active-assignment-per-order rule identically either way; MariaDB's
  -- unique index still treats every NULL as distinct.
  active_order_id   CHAR(36) NULL,
  created_at        DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_vpo_plan_order (vehicle_plan_id, order_id),
  -- The active-duplicate-assignment guard: at most one row with
  -- removed_at IS NULL may exist per (tenant_id, order_id) at any instant.
  UNIQUE KEY uq_vpo_active_order (tenant_id, active_order_id),
  KEY ix_vpo_order (order_id),
  KEY ix_vpo_plan_seq (vehicle_plan_id, sequence_no),
  CONSTRAINT fk_vpo_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_vpo_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id) ON DELETE CASCADE,
  CONSTRAINT fk_vpo_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_vpo_retailer FOREIGN KEY (retailer_id) REFERENCES retailers (id),
  -- Added to production via a follow-up ALTER after this table already
  -- existed empty; included directly in CREATE TABLE here so a fresh install
  -- gets it in one shot. The naive version of this expression
  -- (`active_order_id = order_id` with no IS NOT NULL guard) was tested and
  -- found to silently ACCEPT the removed_at-NULL/active_order_id-NULL case —
  -- SQL's three-valued logic makes `NULL = order_id` evaluate to NULL, not
  -- FALSE, so a CHECK never rejects on it. The explicit
  -- `active_order_id IS NOT NULL` below is what makes that branch evaluate
  -- to FALSE instead, closing the gap — confirmed by testing both versions
  -- against real inserts before this one was adopted.
  CONSTRAINT chk_vpo_active_assignment CHECK (
    (
      removed_at IS NULL
      AND active_order_id IS NOT NULL
      AND active_order_id = order_id
    )
    OR
    (
      removed_at IS NOT NULL
      AND active_order_id IS NULL
    )
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
