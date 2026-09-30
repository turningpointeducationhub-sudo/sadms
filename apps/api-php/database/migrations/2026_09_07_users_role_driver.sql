-- Vehicle Planning Phase 5A — widen users.role to accept DRIVER.
--
-- Purely additive: every existing value (SUPER_ADMIN/SALES_EXECUTIVE/
-- RETAILER) is preserved verbatim, NOT NULL/charset/collation/indexes are
-- untouched. Idempotent — MODIFY COLUMN with the superset enum is safe to
-- run twice; the second run is a no-op change to an already-matching
-- definition.
ALTER TABLE users
  MODIFY COLUMN role ENUM('SUPER_ADMIN','SALES_EXECUTIVE','RETAILER','DRIVER') NOT NULL;
