-- ROLLBACK for M8 (2026_09_26_orders_payment_status_settlement.sql) — GUARDED.
--
-- Only valid when (1) the pre-M8 application code is already back in place (it never writes the new values)
-- and (2) no row holds REFUND_DUE or CREDITED. Narrowing the ENUM while such a row exists would silently turn
-- it into '' (non-strict) or fail (strict) — so this script refuses instead.
--
-- Run the check first; proceed with the ALTER only if it returns 0.
SELECT COUNT(*) AS rows_using_new_values FROM orders WHERE payment_status IN ('REFUND_DUE', 'CREDITED');

-- If (and only if) the count above is 0:
-- ALTER TABLE orders MODIFY payment_status ENUM('UNPAID', 'PARTIAL', 'PAID') NOT NULL DEFAULT 'UNPAID';
