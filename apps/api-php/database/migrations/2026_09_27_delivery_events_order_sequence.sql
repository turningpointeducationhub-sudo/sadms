-- M9 — delivery_events.order_event_seq: the authoritative order in which an order's delivery attempts were recorded.
--
-- Why: created_at is DATETIME(3). Two attempts on the same order recorded within the same millisecond tied, and every
-- reader then broke the tie by nothing (undefined order) or by the random-UUID id — stable, but not the attempt that
-- actually happened last. The new value is assigned by DriverPortalService inside the transaction that already holds
-- the plan and order row locks (MAX()+1 per order), so it reflects the real recording order.
--
-- Additive only: one NULLable column appended at the end of the table (metadata-only / instant on MariaDB 10.3+ and
-- MySQL 8) and one UNIQUE key (NULLs do not collide). No existing row is updated: historical events keep NULL — their
-- created_at values are already distinct (production, 2026-09-27: 10 events, 0 same-order or same-plan ties), so they
-- remain fully ordered by created_at, and no ordering is invented for them.
--
-- Apply BEFORE deploying the code that writes/reads the column.
ALTER TABLE delivery_events
  ADD COLUMN order_event_seq INT UNSIGNED NULL,
  ADD UNIQUE KEY uq_delivery_events_order_seq (order_id, order_event_seq);
