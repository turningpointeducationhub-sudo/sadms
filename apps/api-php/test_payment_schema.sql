-- Throwaway local schema for the Payment/Collection tracking test harness
-- (PaymentService/PaymentController + OrderService cancellation-guard).
-- Not deployed, not applied to production. Minimal columns only — whatever
-- PaymentService.php/PaymentController.php/OrderService.php actually touch,
-- plus payments in its exact live production shape (SHOW CREATE TABLE,
-- confirmed by direct SSH+MySQL audit) with the additive migration columns
-- from database/migrations/2026_09_05_payment_tracking.sql already applied.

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

CREATE TABLE retailers (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  user_id CHAR(36) NULL,
  shop_name VARCHAR(150) NOT NULL,
  code VARCHAR(30) NOT NULL,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OrderService::transition()'s notify() step reads/writes this on every
-- transition (including the CANCELLED path the guard test exercises).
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

CREATE TABLE orders (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  sales_executive_id CHAR(36) NULL,
  order_number VARCHAR(60) NOT NULL,
  status VARCHAR(30) NOT NULL,
  order_date DATETIME NOT NULL,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  paid_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  payment_status ENUM('UNPAID','PARTIAL','PAID','REFUND_DUE','CREDITED') NOT NULL DEFAULT 'UNPAID',
  approved_at DATETIME NULL,
  approved_by_user_id CHAR(36) NULL,
  dispatched_at DATETIME NULL,
  delivered_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  cancel_reason VARCHAR(500) NULL,
  deleted_at DATETIME NULL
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

-- Exact live production shape (SHOW CREATE TABLE payments, confirmed over
-- SSH) plus the four additive migration columns.
CREATE TABLE payments (
  id CHAR(36) NOT NULL,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) DEFAULT NULL,
  retailer_id CHAR(36) NOT NULL,
  received_by_id CHAR(36) DEFAULT NULL,
  amount DECIMAL(14,2) NOT NULL,
  method ENUM('CASH','UPI','CHEQUE','BANK_TRANSFER','CREDIT') NOT NULL DEFAULT 'CASH',
  reference VARCHAR(120) DEFAULT NULL,
  paid_on DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  notes VARCHAR(500) DEFAULT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key VARCHAR(64) NULL,
  reversed_at DATETIME(3) NULL,
  reversed_by_id CHAR(36) NULL,
  reversal_reason VARCHAR(500) NULL,
  PRIMARY KEY (id),
  KEY ix_payments_retailer (tenant_id, retailer_id, paid_on),
  KEY fk_payments_order (order_id),
  KEY fk_payments_retailer (retailer_id),
  KEY ix_payments_tenant_order (tenant_id, order_id),
  KEY ix_payments_received_by (tenant_id, received_by_id, paid_on),
  UNIQUE KEY uq_payments_idempotency (tenant_id, idempotency_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
