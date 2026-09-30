-- Vehicle Planning Phase 5B — Delivery Stops.
--
-- One row per PHYSICAL destination within a plan: (vehicle_plan_id,
-- stop_key), where stop_key = orders.delivery_address_id when the order
-- has one, else falls back to retailer_id. This is deliberately NOT
-- retailer_id alone — production data today happens to have exactly one
-- retailer_addresses row per retailer (confirmed by direct audit: zero
-- retailers currently have more than one address row), but the schema
-- itself already supports multiple addresses per retailer
-- (retailer_addresses.label/is_default), and orders.delivery_address_id is
-- a real per-order FK. Two orders for the same retailer but different
-- delivery addresses must become two separate physical stops, not one —
-- grouping by retailer_id alone would silently merge them.
--
-- stop_key is NOT NULL (unlike the raw delivery_address_id FK column,
-- which stays nullable to mirror orders.delivery_address_id's own
-- nullability) so the UNIQUE KEY below can be enforced by the database
-- itself, not just application-side locking — MySQL/MariaDB's NULL != NULL
-- unique-index semantics would otherwise let two NULL-address orders for
-- the same retailer create two separate stops instead of colliding
-- correctly. Falling back to retailer_id (itself never equal to any real
-- address UUID, by construction) keeps that case correctly grouped too.
--
-- No generated column is used for stop_key — MariaDB forbids ANY generated
-- column (VIRTUAL or STORED) on a table with an ON DELETE CASCADE/SET NULL
-- foreign key, the exact same restriction discovered and documented during
-- Phase 1 for vehicle_plan_orders.active_order_id. stop_key is computed in
-- PHP and stored as a plain column instead.

CREATE TABLE IF NOT EXISTS vehicle_plan_stops (
  id                    CHAR(36)      NOT NULL,
  tenant_id             CHAR(36)      NOT NULL,
  vehicle_plan_id       CHAR(36)      NOT NULL,
  retailer_id           CHAR(36)      NOT NULL,
  delivery_address_id   CHAR(36)      NULL,
  stop_key              CHAR(36)      NOT NULL,
  sequence_no           INT           NOT NULL DEFAULT 0,
  retailer_name         VARCHAR(200)  NOT NULL,
  retailer_code         VARCHAR(30)   NOT NULL,
  delivery_address       VARCHAR(400)  NULL,
  latitude              DECIMAL(10,7) NULL,
  longitude             DECIMAL(10,7) NULL,
  created_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at            DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_vps_plan_stop_key (vehicle_plan_id, stop_key),
  KEY ix_vps_tenant_plan_seq (tenant_id, vehicle_plan_id, sequence_no),
  KEY ix_vps_retailer (retailer_id),
  KEY ix_vps_address (delivery_address_id),
  CONSTRAINT fk_vps_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_vps_plan FOREIGN KEY (vehicle_plan_id) REFERENCES vehicle_plans (id) ON DELETE CASCADE,
  CONSTRAINT fk_vps_retailer FOREIGN KEY (retailer_id) REFERENCES retailers (id),
  CONSTRAINT fk_vps_address FOREIGN KEY (delivery_address_id) REFERENCES retailer_addresses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
