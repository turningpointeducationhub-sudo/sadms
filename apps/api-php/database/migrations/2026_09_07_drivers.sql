-- Vehicle Planning Phase 5A — Driver Master.
--
-- Mirrors sales_executives' proven shape: a profile row (drivers) linked to
-- an optional users row (user_id, nullable so a driver record can exist
-- before/without a login, exactly like retailers.user_id) rather than a
-- role-only design with nowhere to hold code/license_number/notes.
--
-- code VARCHAR(50), wider than Validator's 30-char input limit — same
-- headroom reasoning as vehicles.code/registration_number (Phase 1): the
-- soft-delete mangle prefix `del:{id8}:{original}` (13 chars) must fit
-- alongside a full 30-char code without truncation. Input-length validation
-- stays at 30; only internal storage is widened.
CREATE TABLE IF NOT EXISTS drivers (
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
  UNIQUE KEY uq_drivers_user (user_id),
  KEY ix_drivers_tenant_active (tenant_id, is_active),
  KEY ix_drivers_tenant_deleted (tenant_id, deleted_at),
  KEY ix_drivers_phone (phone),
  CONSTRAINT fk_drivers_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_drivers_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
