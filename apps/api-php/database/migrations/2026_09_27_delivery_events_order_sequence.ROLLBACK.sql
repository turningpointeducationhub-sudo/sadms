-- ROLLBACK for M9 (2026_09_27_delivery_events_order_sequence.sql) — only AFTER the pre-M9 application code is back.
--
-- The pre-M9 code neither writes nor reads order_event_seq, so the column may also simply be LEFT in place (harmless).
-- Dropping it discards the recorded attempt order of any event written after M9; those events then fall back to
-- created_at ordering (with the old undefined / id tie-break for same-millisecond attempts). Check first:
SELECT COUNT(*) AS events_with_sequence FROM delivery_events WHERE order_event_seq IS NOT NULL;

-- Only if you accept losing that information:
-- ALTER TABLE delivery_events DROP INDEX uq_delivery_events_order_seq, DROP COLUMN order_event_seq;
