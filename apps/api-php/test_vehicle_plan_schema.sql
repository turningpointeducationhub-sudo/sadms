-- Throwaway local schema for the Vehicle Plan (Phase 2) test harness.
-- Not deployed, not applied to production. Minimal columns only — whatever
-- VehiclePlanService.php/VehiclePlanController.php actually touch — but
-- production-shaped where it matters: vehicles/vehicle_plans/
-- vehicle_plan_orders exactly match database/migrations/
-- 2026_09_06_vehicle_planning.sql (including chk_vpo_active_assignment,
-- the corrected expression, and the active_order_id plain-column design);
-- number_sequences.document_type includes VEHICLE_PLAN per
-- 2026_09_06_vehicle_plan_number_sequence.sql.

CREATE TABLE tenants (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name VARCHAR(100) NOT NULL,
  role VARCHAR(30) NOT NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sales_executives (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  employee_code VARCHAR(30) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE areas (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(120) NOT NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE routes (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  area_id CHAR(36) NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(120) NOT NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retailers (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  route_id CHAR(36) NULL,
  shop_name VARCHAR(150) NOT NULL,
  code VARCHAR(30) NOT NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retailer_addresses (
  id CHAR(36) PRIMARY KEY,
  retailer_id CHAR(36) NOT NULL,
  address_line1 VARCHAR(191) NOT NULL,
  city VARCHAR(80) NULL,
  pincode VARCHAR(6) NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  sales_executive_id CHAR(36) NULL,
  delivery_address_id CHAR(36) NULL,
  order_number VARCHAR(60) NOT NULL,
  status VARCHAR(30) NOT NULL,
  order_date DATETIME NOT NULL,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_quantity DECIMAL(14,3) NOT NULL DEFAULT 0,
  total_weight_kg DECIMAL(14,3) NOT NULL DEFAULT 0,
  total_volume_ltr DECIMAL(14,3) NOT NULL DEFAULT 0,
  delivered_at DATETIME(3) NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
  id CHAR(36) PRIMARY KEY,
  order_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  product_name VARCHAR(200) NOT NULL,
  sku VARCHAR(50) NOT NULL,
  unit_code VARCHAR(10) NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  weight_kg DECIMAL(14,3) NOT NULL DEFAULT 0,
  volume_ltr DECIMAL(14,3) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NULL,
  action VARCHAR(60) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id CHAR(36) NULL,
  description VARCHAR(500) NOT NULL,
  changes TEXT NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exact production shape (SHOW CREATE TABLE, confirmed over SSH) plus the
-- 2026_09_06_vehicle_plan_number_sequence.sql widened enum.
CREATE TABLE number_sequences (
  id CHAR(36) NOT NULL,
  tenant_id CHAR(36) NOT NULL,
  document_type ENUM('PURCHASE_ORDER','INVOICE','DELIVERY_CHALLAN','CREDIT_NOTE','VEHICLE_PLAN') NOT NULL,
  financial_year VARCHAR(9) NOT NULL,
  prefix VARCHAR(12) NOT NULL,
  current_value INT NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_number_sequences (tenant_id, document_type, financial_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicles (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  code                  VARCHAR(50)   NOT NULL,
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
  UNIQUE KEY uq_vehicles_tenant_reg (tenant_id, registration_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicle_plans (
  id                            CHAR(36)      NOT NULL,
  tenant_id                     CHAR(36)      NOT NULL,
  plan_number                   VARCHAR(40)   NOT NULL,
  plan_date                     DATE          NOT NULL,
  vehicle_id                    CHAR(36)      NOT NULL,
  driver_name                   VARCHAR(160)  NOT NULL,
  driver_phone                  VARCHAR(15)   NOT NULL,
  driver_id                     CHAR(36)      NULL,
  vehicle_registration_number   VARCHAR(20)   NOT NULL,
  vehicle_type                  VARCHAR(40)   NULL,
  vehicle_max_weight_kg         DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  vehicle_max_volume_ltr        DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  primary_route_id              CHAR(36)      NULL,
  primary_area_id               CHAR(36)      NULL,
  -- Vehicle Planning Phase 5E (Godown/Dispatch Location) — was
  -- missing from this schema; production has all five.
  godown_id                     CHAR(36)      NULL,
  dispatch_location_name        VARCHAR(160)  NULL,
  dispatch_address              VARCHAR(400)  NULL,
  dispatch_latitude             DECIMAL(10,7) NULL,
  dispatch_longitude            DECIMAL(10,7) NULL,
  status                        ENUM('DRAFT','PLANNED','DISPATCHED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  notes                         VARCHAR(1000) NULL,
  created_by_user_id            CHAR(36)      NOT NULL,
  planned_at                    DATETIME(3)   NULL,
  dispatched_at                 DATETIME(3)   NULL,
  completed_at                  DATETIME(3)   NULL,
  -- Vehicle Planning Phase 6D1
  completed_by_user_id          CHAR(36)      NULL,
  completion_notes              VARCHAR(1000) NULL,
  completion_snapshot           LONGTEXT      NULL,
  cancelled_at                  DATETIME(3)   NULL,
  cancel_reason                 VARCHAR(500)  NULL,
  created_at                    DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at                    DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at                    DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vplans_tenant_number (tenant_id, plan_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New in Phase 5B — mirrors 2026_09_08_vehicle_plan_stops.sql exactly.
CREATE TABLE vehicle_plan_stops (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  vehicle_plan_id       CHAR(36)      NOT NULL,
  retailer_id           CHAR(36)      NOT NULL,
  delivery_address_id   CHAR(36)      NULL,
  stop_key              CHAR(36)      NOT NULL,
  sequence_no           INT           NOT NULL DEFAULT 0,
  retailer_name         VARCHAR(200)  NOT NULL,
  retailer_code         VARCHAR(30)   NOT NULL,
  delivery_address      VARCHAR(400)  NULL,
  latitude              DECIMAL(10,7) NULL,
  longitude             DECIMAL(10,7) NULL,
  created_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_vps_plan_stop_key (vehicle_plan_id, stop_key),
  KEY ix_vps_tenant_plan_seq (tenant_id, vehicle_plan_id, sequence_no),
  KEY ix_vps_retailer (retailer_id),
  KEY ix_vps_address (delivery_address_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicle_plan_orders (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  vehicle_plan_id       CHAR(36)      NOT NULL,
  order_id              CHAR(36)      NOT NULL,
  sequence_no           INT           NOT NULL DEFAULT 0,
  route_id              CHAR(36)      NULL,
  route_name            VARCHAR(120)  NULL,
  area_id               CHAR(36)      NULL,
  area_name             VARCHAR(120)  NULL,
  retailer_id           CHAR(36)      NOT NULL,
  vehicle_plan_stop_id  CHAR(36)      NULL,
  retailer_name         VARCHAR(200)  NOT NULL,
  retailer_code         VARCHAR(30)   NOT NULL,
  delivery_address      VARCHAR(400)  NULL,
  removed_at            DATETIME(3)   NULL,
  active_order_id       CHAR(36)      NULL,
  created_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_vpo_plan_order (vehicle_plan_id, order_id),
  UNIQUE KEY uq_vpo_active_order (tenant_id, active_order_id),
  CONSTRAINT chk_vpo_active_assignment CHECK (
    (removed_at IS NULL AND active_order_id IS NOT NULL AND active_order_id = order_id)
    OR
    (removed_at IS NOT NULL AND active_order_id IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Added for Vehicle Planning Phase 6A: delivery_events has an FK to
-- drivers, which this older schema (predating Phase 5A) never carried
-- even though vehicle_plans.driver_id already did.
CREATE TABLE drivers (
  id              CHAR(36)      NOT NULL,
  tenant_id       CHAR(36)      NOT NULL,
  user_id         CHAR(36)      NULL,
  code            VARCHAR(50)   NOT NULL,
  name            VARCHAR(160)  NOT NULL,
  phone           VARCHAR(15)   NOT NULL,
  license_number  VARCHAR(40)   NULL,
  is_active       TINYINT(1)    NOT NULL DEFAULT 1,
  notes           VARCHAR(1000) NULL,
  created_at      DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at      DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at      DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_drivers_tenant_code (tenant_id, code),
  UNIQUE KEY uq_drivers_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vehicle Planning Phase 6A — delivery_events (verbatim from
-- database/migrations/2026_09_08_delivery_events.sql), added here because
-- VehiclePlanService::present()/deliveryProgress() now reads this table on
-- every plan list/detail/create/dispatch response. Test-fixture-only
-- addition, copied exactly rather than reinvented.
CREATE TABLE IF NOT EXISTS delivery_events (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  vehicle_plan_stop_id   CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NULL,
  event_type             ENUM('ARRIVED', 'DELIVERED', 'FAILED', 'SKIPPED') NOT NULL,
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
  order_event_seq INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_events_order_seq (order_id, order_event_seq),
  UNIQUE KEY uq_delivery_events_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_delivery_events_stop_arrival (vehicle_plan_stop_id, stop_arrival_flag),
  KEY ix_delivery_events_plan (vehicle_plan_id, created_at),
  KEY ix_delivery_events_order (order_id, created_at),
  KEY ix_delivery_events_stop (vehicle_plan_stop_id, created_at),
  CONSTRAINT fk_delivery_events_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_events_plan   FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_events_stop   FOREIGN KEY (vehicle_plan_stop_id) REFERENCES vehicle_plan_stops (id) ON DELETE CASCADE,
  CONSTRAINT fk_delivery_events_order  FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_delivery_events_driver FOREIGN KEY (recorded_by_driver_id) REFERENCES drivers (id),
  CONSTRAINT fk_delivery_events_user   FOREIGN KEY (recorded_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_delivery_events_type_shape CHECK (
    (event_type = 'ARRIVED' AND order_id IS NULL AND stop_arrival_flag = 1)
    OR
    (event_type <> 'ARRIVED' AND order_id IS NOT NULL AND stop_arrival_flag IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- P28b (2026-10-13) — the parts of migration M12 this suite's code paths need (Complete Plan writes expected
-- returns). This database has no delivery_rejection_returns table, so only these two statements apply,
-- without foreign keys (this minimal schema lacks some referenced tables; production M12 has them).
CREATE TABLE IF NOT EXISTS trip_return_expectations (
  id                     CHAR(36)      NOT NULL,
  tenant_id              CHAR(36)      NOT NULL,
  vehicle_plan_id        CHAR(36)      NOT NULL,
  vehicle_plan_order_id  CHAR(36)      NOT NULL,
  order_id               CHAR(36)      NOT NULL,
  order_item_id          CHAR(36)      NOT NULL,
  product_id             CHAR(36)      NOT NULL,
  unit_code              VARCHAR(10)   NOT NULL,
  planned_qty            DECIMAL(14,3) NOT NULL,
  delivered_qty          DECIMAL(14,3) NOT NULL,
  not_accepted_qty       DECIMAL(14,3) NOT NULL,
  expected_qty           DECIMAL(14,3) NOT NULL,
  source                 ENUM('UNACTIONED_AT_COMPLETION') NOT NULL DEFAULT 'UNACTIONED_AT_COMPLETION',
  quantity_basis         ENUM('PLANNED_LOADING_NOT_RECORDED') NOT NULL DEFAULT 'PLANNED_LOADING_NOT_RECORDED',
  created_by_user_id     CHAR(36)      NOT NULL,
  created_at             DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_tre_membership_item (vehicle_plan_order_id, order_item_id),
  KEY ix_tre_tenant_plan (tenant_id, vehicle_plan_id),
  KEY ix_tre_tenant_order (tenant_id, order_id),
  KEY ix_tre_tenant_order_item (tenant_id, order_item_id),
  CONSTRAINT chk_tre_expected_positive CHECK (expected_qty > 0),
  CONSTRAINT chk_tre_equation CHECK (expected_qty = planned_qty - delivered_qty - not_accepted_qty)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE vehicle_plans ADD COLUMN IF NOT EXISTS trip_returns_recorded_at DATETIME(3) NULL AFTER completion_snapshot;

-- P28b (2026-10-14) — M12's control row (go-live cut-off, recovery mode, legacy exception), same definition.
CREATE TABLE IF NOT EXISTS trip_reconciliation_control (
  id                       TINYINT UNSIGNED NOT NULL,
  go_live_at               DATETIME(3) NULL,
  writes_mode              ENUM('ACTIVE','RECEIPTS_PAUSED','ALL_PAUSED') NOT NULL DEFAULT 'ACTIVE',
  legacy_cancel_exception  ENUM('DISABLED','ENABLED') NOT NULL DEFAULT 'DISABLED',
  note                     VARCHAR(500) NULL,
  updated_at               DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  CONSTRAINT chk_trc_single_row CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO trip_reconciliation_control (id) VALUES (1);
