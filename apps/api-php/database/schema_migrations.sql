-- PROPOSED (not yet run): migration tracking table + ledger rows for migrations VERIFIED applied by structure comparison on 2026-09-21.
-- applied_at is unknown for these historical files (NULL); verified_at/verified_via record the evidence. Apply with the reviewed Package P7.
CREATE TABLE IF NOT EXISTS schema_migrations (
  filename     VARCHAR(191) NOT NULL PRIMARY KEY,
  applied_at   DATETIME(3)  NULL,
  verified_at  DATETIME(3)  NULL,
  verified_via VARCHAR(191) NULL,
  notes        VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (filename, applied_at, verified_at, verified_via) VALUES
  ('2026_09_04_order_rate_change_requests.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_05_payment_tracking.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_06_vehicle_plan_number_sequence.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_06_vehicle_planning.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_07_drivers.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_07_users_role_driver.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_07_vehicle_plan_driver_id.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_delivery_events.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_godowns.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_vehicle_plan_completion.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_vehicle_plan_godown_id.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_vehicle_plan_orders_stop_id.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_08_vehicle_plan_stops.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_09_pod_evidence.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_10_delivery_events_pod_exceptions.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_10_partial_delivery_foundation.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_12_partial_delivery_closures.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL'),
  ('2026_09_18_credit_notes_idempotency.sql', NULL, '2026-09-21 00:00:00.000', 'structure comparison vs production DDL');

-- After each future migration, record it: INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via) VALUES ('<file>', NOW(3), NOW(3), 'post-apply reconciliation');
