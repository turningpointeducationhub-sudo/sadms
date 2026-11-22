-- Throwaway local schema for the Tally sync tests (test_tally_sync.php). Not deployed.
-- Production column shapes (prod_schema_structure_2026-09-21.sql + later migrations) for every column the sync reads.
-- The sync's own tables, the CA export batches and the invoice issue snapshots come from applying the REAL migration
-- files (see test_tally_sync_bootstrap.php), not copies.

CREATE TABLE tenants (
  id CHAR(36) PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  state_code VARCHAR(2) NOT NULL DEFAULT '27',
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name VARCHAR(160) NOT NULL,
  role VARCHAR(30) NOT NULL,
  deleted_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
  id CHAR(36) NOT NULL,
  tenant_id CHAR(36) NOT NULL,
  `key` VARCHAR(100) NOT NULL,
  value TEXT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_settings (tenant_id, `key`)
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

CREATE TABLE retailers (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(30) NOT NULL,
  shop_name VARCHAR(200) NOT NULL,
  owner_name VARCHAR(160) NULL,
  phone VARCHAR(15) NULL,
  email VARCHAR(191) NULL,
  gstin VARCHAR(15) NULL,
  pan VARCHAR(10) NULL,
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  deleted_at DATETIME(3) NULL,
  UNIQUE KEY uq_retailers_code (tenant_id, code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retailer_addresses (
  id CHAR(36) PRIMARY KEY,
  retailer_id CHAR(36) NOT NULL,
  address_line1 VARCHAR(191) NOT NULL,
  address_line2 VARCHAR(191) NULL,
  city VARCHAR(80) NULL,
  state_code VARCHAR(2) NULL,
  pincode VARCHAR(6) NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE units (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  code VARCHAR(10) NOT NULL,
  name VARCHAR(60) NOT NULL,
  decimal_places TINYINT(4) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tax_rates (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  name VARCHAR(60) NOT NULL,
  rate DECIMAL(5,2) NOT NULL,
  cess_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  sku VARCHAR(50) NOT NULL,
  name VARCHAR(200) NOT NULL,
  hsn_code VARCHAR(8) NULL,
  unit_id CHAR(36) NOT NULL,
  tax_rate_id CHAR(36) NOT NULL,
  deleted_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  delivery_address_id CHAR(36) NULL,
  order_number VARCHAR(40) NOT NULL,
  status ENUM('PENDING','APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED','CANCELLED','REJECTED') NOT NULL DEFAULT 'PENDING',
  order_date DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  dispatched_at DATETIME(3) NULL,
  cancel_reason VARCHAR(500) NULL,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  payment_status ENUM('UNPAID','PARTIAL','PAID') NOT NULL DEFAULT 'UNPAID',
  paid_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  deleted_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invoices (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  invoice_number VARCHAR(40) NOT NULL,
  invoice_date DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  is_inter_state TINYINT(1) NOT NULL DEFAULT 0,
  place_of_supply VARCHAR(2) NULL,
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  taxable_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  round_off DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  UNIQUE KEY uq_invoice_order (order_id),
  UNIQUE KEY uq_invoice_number (tenant_id, invoice_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
  id CHAR(36) PRIMARY KEY,
  order_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  product_name VARCHAR(200) NOT NULL,
  sku VARCHAR(50) NOT NULL,
  hsn_code VARCHAR(8) NULL,
  unit_code VARCHAR(10) NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  unit_price DECIMAL(14,2) NOT NULL,
  discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  tax_rate DECIMAL(5,2) NOT NULL,
  cess_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  taxable_amount DECIMAL(14,2) NOT NULL,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  line_total DECIMAL(14,2) NOT NULL,
  is_free_item TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NULL,
  retailer_id CHAR(36) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  method ENUM('CASH','UPI','CHEQUE','BANK_TRANSFER','CREDIT') NOT NULL DEFAULT 'CASH',
  reference VARCHAR(120) NULL,
  paid_on DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  reversed_at DATETIME(3) NULL,
  reversal_reason VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE credit_notes (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NOT NULL,
  invoice_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  credit_note_number VARCHAR(40) NOT NULL,
  status ENUM('DRAFT','ISSUED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  reason VARCHAR(500) NULL,
  is_inter_state TINYINT(1) NOT NULL DEFAULT 0,
  place_of_supply VARCHAR(2) NULL,
  taxable_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  round_off DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  finalized_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE credit_note_items (
  id CHAR(36) PRIMARY KEY,
  credit_note_id CHAR(36) NOT NULL,
  order_item_id CHAR(36) NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  rate DECIMAL(14,2) NOT NULL,
  tax_rate DECIMAL(5,2) NOT NULL,
  taxable_amount DECIMAL(14,2) NOT NULL,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  cess_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  line_total DECIMAL(14,2) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refunds (
  id CHAR(36) PRIMARY KEY,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NOT NULL,
  retailer_id CHAR(36) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  payout_date DATE NOT NULL,
  method ENUM('CASH','BANK_TRANSFER') NOT NULL,
  reference VARCHAR(120) NOT NULL,
  recorded_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  corrected_at DATETIME(3) NULL,
  correction_reason VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
