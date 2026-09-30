-- Vehicle Planning Phase 5E — Godown / Dispatch Location Master.
--
-- A logistics starting-location master only — deliberately NOT a
-- multi-warehouse inventory model. products.stock_qty remains one flat
-- pool per tenant, untouched by this table; nothing here references
-- products, stock_movements, or order_items.
--
-- Same shape as drivers/vehicles (2026_09_06_vehicle_planning.sql,
-- 2026_09_07_drivers.sql): tenant-scoped code+name master, soft-delete via
-- deleted_at + a mangled code (freed for reuse), SUPER_ADMIN-only CRUD.
--
-- latitude/longitude are DECIMAL(10,7), matching retailer_addresses and
-- vehicle_plan_stops exactly, and are NULLABLE — GPS is never required to
-- create or activate a godown (see GodownController's own validation:
-- both present or both absent, range-checked, (0,0) rejected as
-- unavailable, exactly the vehicle_plan_stops rule from Phase 5B).
--
-- is_default has no DB-level "at most one per tenant" guard: MariaDB
-- forbids a generated/virtual column on a table with an ON DELETE
-- CASCADE/SET NULL foreign key (the exact restriction discovered during
-- Phase 1 for vehicle_plan_orders.active_order_id, and re-confirmed here
-- rather than assumed) — a functional-unique-index workaround would hit
-- that same wall against fk_godowns_tenant below. The invariant is
-- enforced in GodownController instead, via a deterministic tenant-level
-- lock (Database::lockRow('tenants', ...) before clearing/setting
-- is_default) — see that controller's own doc comment for the exact
-- transaction shape and its documented limitation.

CREATE TABLE IF NOT EXISTS godowns (
  id           CHAR(36)      NOT NULL,
  tenant_id    CHAR(36)      NOT NULL,
  code         VARCHAR(50)   NOT NULL,
  name         VARCHAR(160)  NOT NULL,
  address      VARCHAR(400)  NULL,
  latitude     DECIMAL(10,7) NULL,
  longitude    DECIMAL(10,7) NULL,
  is_default   TINYINT(1)    NOT NULL DEFAULT 0,
  is_active    TINYINT(1)    NOT NULL DEFAULT 1,
  notes        VARCHAR(1000) NULL,
  created_at   DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at   DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at   DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_godowns_tenant_code (tenant_id, code),
  KEY ix_godowns_tenant_active (tenant_id, is_active),
  KEY ix_godowns_tenant_default (tenant_id, is_default),
  CONSTRAINT fk_godowns_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
