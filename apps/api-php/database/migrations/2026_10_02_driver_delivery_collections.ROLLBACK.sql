-- ROLLBACK for M10 (2026_10_02_driver_delivery_collections.sql) — only AFTER the pre-P21 application code is back.
--
-- The pre-P21 code neither reads nor writes delivery_collections or delivery_events.delivery_outcome/delivery_outcome_reason, so they may simply
-- be LEFT in place (harmless) — that is the recommended rollback. Dropping them discards the record of which payment
-- choice each driver made and every pending/cleared/bounced cheque. Payments that P21 already wrote (CASH/UPI, cleared
-- cheques) live in `payments` and are NOT touched by this rollback. Check first:
SELECT status, method, COUNT(*) AS n, SUM(amount) AS total FROM delivery_collections GROUP BY status, method;
SELECT COUNT(*) AS events_with_outcome FROM delivery_events WHERE delivery_outcome IS NOT NULL;

-- A CHEQUE_PENDING row is a physical cheque the office still holds: resolve it (or record it by hand) BEFORE dropping.
-- Only if you accept losing that information:
-- DROP TABLE delivery_collections;
-- ALTER TABLE delivery_events DROP COLUMN delivery_outcome, DROP COLUMN delivery_outcome_reason;
