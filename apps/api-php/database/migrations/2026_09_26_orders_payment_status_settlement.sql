-- M8 — orders.payment_status becomes the SETTLEMENT status (2026-09-26 payment-status consistency task).
--
-- Additive only: APPENDS two values to the existing ENUM. The three existing values keep their positions and
-- names, every existing row keeps its value, the default stays 'UNPAID'. No row is updated by this migration.
--
--   UNPAID      something left to collect, nothing retained
--   PARTIAL     something left to collect, some money retained
--   PAID        nothing left to collect, money retained covers it
--   REFUND_DUE  money is owed back to the retailer (a completed refund has not yet cleared it)   [new]
--   CREDITED    issued credit notes reduced the invoice to zero and no money is retained          [new]
--
-- The value is computed only by OrderFinancialPosition::settlementStatus() and written only by
-- PaymentService::refreshPaymentState(), inside every payment / reversal / credit-note / refund / refund-
-- correction transaction. Apply BEFORE deploying that code: the new code may write the new values.
--
-- Appending ENUM members at the end is a metadata-only change on MariaDB 10.3+ / MySQL 8 (no table rebuild).
ALTER TABLE orders
  MODIFY payment_status ENUM('UNPAID', 'PARTIAL', 'PAID', 'REFUND_DUE', 'CREDITED') NOT NULL DEFAULT 'UNPAID';
