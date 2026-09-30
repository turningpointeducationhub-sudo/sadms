-- Order-specific rate approval workflow.
--
-- One row per Sales Executive request to override a single order_item's
-- unit_price for one order only. The request row itself never changes
-- price anywhere — approval writes the new rate onto that one order_item
-- (see RateChangeRequestController::approve()); products.retailer_price
-- and price_list_items.price are never touched by this table or the code
-- that reads/writes it.
--
-- NOT executed against production by this change. Apply the same way any
-- other schema change here has been applied: backup database/schema.sql
-- and the live database first, then run this file, then update schema.sql
-- to match (schema.sql is already known to have drifted from live several
-- times before — see sadms-vite-deploy-rules — so keep that step deliberate).
--
-- FK ON DELETE behavior matches the existing beat_change_requests /
-- order_items conventions exactly:
--   tenant_id            CASCADE  (fk_bcr_tenant, fk_orders_tenant)
--   order_id              CASCADE  (fk_items_order — a child row of the order)
--   order_item_id          CASCADE  (a child row of the specific line)
--   sales_executive_id      CASCADE  (fk_bcr_exec)
--   decided_by_id          SET NULL (fk_bcr_decided_by — a departed admin
--                                     shouldn't take the audit row with them)
--   product_id             no ON DELETE clause / RESTRICT (fk_items_product —
--                                     matches order_items exactly: a product
--                                     with order history, or now request
--                                     history, cannot be hard-deleted)

CREATE TABLE IF NOT EXISTS order_rate_change_requests (
  id CHAR(36) NOT NULL,
  tenant_id CHAR(36) NOT NULL,
  order_id CHAR(36) NOT NULL,
  order_item_id CHAR(36) NOT NULL,
  product_id CHAR(36) NOT NULL,
  sales_executive_id CHAR(36) NOT NULL,
  original_rate DECIMAL(14,2) NOT NULL,
  requested_rate DECIMAL(14,2) NOT NULL,
  reason VARCHAR(500) NULL,
  status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  requested_at DATETIME(3) NOT NULL,
  decided_by_id CHAR(36) NULL,
  decided_at DATETIME(3) NULL,
  remarks VARCHAR(500) NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_orr_tenant_status (tenant_id, status),
  KEY ix_orr_order (order_id),
  KEY ix_orr_item (order_item_id),
  KEY fk_orr_product (product_id),
  KEY fk_orr_exec (sales_executive_id),
  KEY fk_orr_decided_by (decided_by_id),
  CONSTRAINT fk_orr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
  CONSTRAINT fk_orr_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_orr_item FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE,
  CONSTRAINT fk_orr_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_orr_exec FOREIGN KEY (sales_executive_id) REFERENCES sales_executives (id) ON DELETE CASCADE,
  CONSTRAINT fk_orr_decided_by FOREIGN KEY (decided_by_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
