-- Throwaway local schema for the Godown / Dispatch Location (Vehicle
-- Planning Phase 5E) test harness. Not deployed, not applied to
-- production — see test_godown_bootstrap.php.
--
-- Copied from test_driver_portal_schema.sql (Phase 5D's own schema) with
-- exactly what Phase 5E code actually needs: the new `godowns` table, and
-- vehicle_plans gains godown_id/dispatch_location_name/dispatch_address/
-- dispatch_latitude/dispatch_longitude — the two new migrations being
-- tested (2026_09_08_godowns.sql and 2026_09_08_vehicle_plan_godown_id.sql).

CREATE TABLE tenants (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  slug VARCHAR(80) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  state_code VARCHAR(10) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name VARCHAR(160) NOT NULL,
  email VARCHAR(191) NULL,
  phone VARCHAR(15) NULL,
  password_hash VARCHAR(255) NOT NULL DEFAULT '',
  role VARCHAR(30) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME(3) NULL,
  avatar_url VARCHAR(500) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refresh_tokens (
  id CHAR(36) PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  session_id CHAR(36) NOT NULL,
  expires_at DATETIME NOT NULL,
  user_agent VARCHAR(255) NULL,
  ip_address VARCHAR(45) NULL,
  revoked_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id CHAR(36) PRIMARY KEY,
  identifier VARCHAR(191) NOT NULL,
  ip_address VARCHAR(45) NULL,
  successful TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sales_executives (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  employee_code VARCHAR(30) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  deleted_at DATETIME NULL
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
  user_id CHAR(36) NULL,
  route_id CHAR(36) NULL,
  shop_name VARCHAR(150) NOT NULL,
  code VARCHAR(30) NOT NULL,
  phone VARCHAR(15) NULL,
  allow_direct_ordering TINYINT(1) NOT NULL DEFAULT 0,
  outstanding_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retailer_addresses (
  id CHAR(36) PRIMARY KEY,
  retailer_id CHAR(36) NOT NULL,
  address_line1 VARCHAR(191) NOT NULL,
  city VARCHAR(80) NULL,
  pincode VARCHAR(6) NULL,
  state_code VARCHAR(10) NULL,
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
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
  discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  taxable_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  round_off DECIMAL(6,2) NOT NULL DEFAULT 0,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_quantity DECIMAL(14,3) NOT NULL DEFAULT 0,
  total_weight_kg DECIMAL(14,3) NOT NULL DEFAULT 0,
  total_volume_ltr DECIMAL(14,3) NOT NULL DEFAULT 0,
  dispatched_at DATETIME NULL,
  delivered_at DATETIME(3) NULL,
  approved_at DATETIME(3) NULL,
  approved_by_user_id CHAR(36) NULL,
  cancelled_at DATETIME(3) NULL,
  cancel_reason VARCHAR(500) NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name VARCHAR(150) NOT NULL,
  stock_qty DECIMAL(14,3) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoices (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  invoice_number VARCHAR(60) NOT NULL,
  invoice_date DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), -- production column (prod_schema_structure_2026-09-21.sql); read by InvoiceIssueSnapshot (2026-10-05)
  is_inter_state TINYINT(1) NOT NULL DEFAULT 0,
  place_of_supply VARCHAR(10) NULL,
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
  discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  taxable_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  round_off DECIMAL(6,2) NOT NULL DEFAULT 0,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY uq_invoice_order (order_id),
  UNIQUE KEY uq_invoice_number (tenant_id, invoice_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  order_id CHAR(36) NULL,
  type VARCHAR(20) NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  balance_after DECIMAL(14,3) NOT NULL,
  reference VARCHAR(60) NULL,
  remarks VARCHAR(255) NULL,
  created_by_user_id CHAR(36) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
  id CHAR(36) PRIMARY KEY,
  order_id CHAR(36) NOT NULL,
  changed_by_user_id CHAR(36) NULL,
  from_status VARCHAR(30) NULL,
  to_status VARCHAR(30) NOT NULL,
  remarks VARCHAR(500) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  type VARCHAR(40) NOT NULL,
  title VARCHAR(200) NOT NULL,
  message VARCHAR(500) NOT NULL,
  link_url VARCHAR(255) NULL,
  read_at DATETIME NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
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

-- New in Phase 5E — mirrors 2026_09_08_godowns.sql exactly.
CREATE TABLE godowns (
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
  UNIQUE KEY uq_godowns_tenant_code (tenant_id, code)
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

-- Vehicle Planning Phase 6A delivery_events (mirrors the real migration exactly)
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
  order_event_seq INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_events_order_seq (order_id, order_event_seq),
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

-- Added for Vehicle Planning Phase 6B: OrderService::transition()'s
-- CANCELLED path reads payments (to block cancelling an order with an
-- unreversed payment) — this table never existed in the shared delivery
-- test schema before now since no earlier phase's suite reached that path.
CREATE TABLE payments (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NULL,
  retailer_id CHAR(36) NOT NULL,
  received_by_id CHAR(36) NULL,
  amount DECIMAL(14,2) NOT NULL,
  method VARCHAR(20) NOT NULL DEFAULT 'CASH',
  reference VARCHAR(120) NULL,
  paid_on DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  notes VARCHAR(500) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key VARCHAR(64) NULL,
  reversed_at DATETIME(3) NULL,
  reversed_by_id CHAR(36) NULL,
  reversal_reason VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Added for the Phase 6B Financial Safety Gate: OrderService::transition()'s
-- DELIVERED path calls creditTargets(), which reads/updates `targets` — this
-- table never existed in the shared delivery test schema before now since
-- no earlier phase's suite reached the DELIVERED transition at all.
-- Verbatim from production's SHOW CREATE TABLE.
CREATE TABLE targets (
  id CHAR(36) NOT NULL,
  tenant_id CHAR(36) NOT NULL,
  sales_executive_id CHAR(36) NOT NULL,
  period ENUM('DAILY','WEEKLY','MONTHLY','QUARTERLY','YEARLY') NOT NULL,
  metric ENUM('WEIGHT_KG','REVENUE','ORDER_COUNT','RETAILER_COUNT') NOT NULL DEFAULT 'WEIGHT_KG',
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  target_value DECIMAL(14,3) NOT NULL,
  achieved_value DECIMAL(14,3) NOT NULL DEFAULT 0.000,
  incentive_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_target (sales_executive_id, period, metric, period_start),
  KEY ix_targets_period (tenant_id, period_start, period_end),
  CONSTRAINT fk_targets_exec FOREIGN KEY (sales_executive_id) REFERENCES sales_executives (id) ON DELETE CASCADE,
  CONSTRAINT fk_targets_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- P28a (2026-10-13) — `units` exactly as in production (the product unit master). DeliveryReconciliationService /
-- DeliveryReturnService now read units.decimal_places for the whole-unit rule, as DriverPortalService already did.
-- Left empty by these suites: a missing unit row means the default of 3 decimals, i.e. the behaviour before P28a.
CREATE TABLE IF NOT EXISTS `units` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(10) NOT NULL,
  `name` varchar(60) NOT NULL,
  `decimal_places` tinyint(4) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_units_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_units_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
