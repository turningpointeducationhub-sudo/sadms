-- Throwaway local schema for the Vehicle Master test harness
-- (VehicleController). Not deployed, not applied to production.
-- vehicles is the exact shape from
-- database/migrations/2026_09_06_vehicle_planning.sql; the other two tables
-- are the minimal columns Audit::record()/Auth need to run unmodified.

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
  UNIQUE KEY uq_vehicles_tenant_reg (tenant_id, registration_number),
  KEY ix_vehicles_tenant (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
