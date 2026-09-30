-- SADMS production schema, STRUCTURE ONLY (SHOW CREATE TABLE, read-only, no data). Captured 2026-09-21.
-- Server: 11.8.9-MariaDB-log
SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS `areas`;
CREATE TABLE `areas` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `city` varchar(80) DEFAULT NULL,
  `state_code` varchar(2) DEFAULT NULL,
  `pincode` varchar(6) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_areas_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_areas_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `attendance_records`;
CREATE TABLE `attendance_records` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `attendance_date` date NOT NULL,
  `punch_in_time` time DEFAULT NULL,
  `punch_in_selfie` varchar(500) DEFAULT NULL,
  `punch_in_latitude` decimal(10,7) DEFAULT NULL,
  `punch_in_longitude` decimal(10,7) DEFAULT NULL,
  `punch_in_accuracy` decimal(10,2) DEFAULT NULL,
  `punch_in_location_at` datetime(3) DEFAULT NULL,
  `active_route_id` char(36) DEFAULT NULL,
  `punch_out_time` time DEFAULT NULL,
  `punch_out_selfie` varchar(500) DEFAULT NULL,
  `punch_out_latitude` decimal(10,7) DEFAULT NULL,
  `punch_out_longitude` decimal(10,7) DEFAULT NULL,
  `punch_out_accuracy` decimal(10,2) DEFAULT NULL,
  `punch_out_location_at` datetime(3) DEFAULT NULL,
  `target_completed` tinyint(1) NOT NULL DEFAULT 0,
  `remarks` text DEFAULT NULL,
  `working_duration` time DEFAULT NULL,
  `status` varchar(20) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  `self_target_kg` decimal(14,3) DEFAULT NULL,
  `self_target_volume_ltr` decimal(14,3) DEFAULT NULL,
  `achieved_kg` decimal(14,3) DEFAULT NULL,
  `achieved_volume_ltr` decimal(14,3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_unique` (`tenant_id`,`sales_executive_id`,`attendance_date`),
  KEY `ix_attendance_exec` (`tenant_id`,`sales_executive_id`),
  KEY `ix_attendance_date` (`attendance_date`),
  KEY `ix_attendance_status` (`status`),
  KEY `fk_attendance_exec` (`sales_executive_id`),
  KEY `ix_attendance_active_route` (`active_route_id`),
  CONSTRAINT `fk_attendance_active_route` FOREIGN KEY (`active_route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_attendance_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attendance_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `action` varchar(60) NOT NULL,
  `entity_type` varchar(60) NOT NULL,
  `entity_id` varchar(64) DEFAULT NULL,
  `description` varchar(500) DEFAULT NULL,
  `changes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`changes`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_audit_tenant` (`tenant_id`,`created_at`),
  KEY `ix_audit_entity` (`tenant_id`,`entity_type`,`entity_id`),
  KEY `fk_audit_user` (`user_id`),
  CONSTRAINT `fk_audit_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `banners`;
CREATE TABLE `banners` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `title` varchar(160) NOT NULL,
  `image_url` varchar(500) NOT NULL,
  `link_url` varchar(500) DEFAULT NULL,
  `audience` enum('RETAILER','SALES_EXECUTIVE','BOTH') NOT NULL DEFAULT 'BOTH',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `valid_from` datetime(3) DEFAULT NULL,
  `valid_until` datetime(3) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_banners_tenant` (`tenant_id`),
  CONSTRAINT `fk_banners_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `beat_change_requests`;
CREATE TABLE `beat_change_requests` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `attendance_record_id` char(36) NOT NULL,
  `from_route_id` char(36) DEFAULT NULL,
  `requested_route_id` char(36) NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `requested_at` datetime(3) NOT NULL,
  `decided_by_id` char(36) DEFAULT NULL,
  `decided_at` datetime(3) DEFAULT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_bcr_exec_status` (`tenant_id`,`sales_executive_id`,`status`),
  KEY `ix_bcr_attendance` (`attendance_record_id`),
  KEY `fk_bcr_from_route` (`from_route_id`),
  KEY `fk_bcr_requested_route` (`requested_route_id`),
  KEY `fk_bcr_decided_by` (`decided_by_id`),
  KEY `fk_bcr_exec` (`sales_executive_id`),
  CONSTRAINT `fk_bcr_attendance` FOREIGN KEY (`attendance_record_id`) REFERENCES `attendance_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bcr_decided_by` FOREIGN KEY (`decided_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bcr_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bcr_from_route` FOREIGN KEY (`from_route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_bcr_requested_route` FOREIGN KEY (`requested_route_id`) REFERENCES `routes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bcr_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `brands`;
CREATE TABLE `brands` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `company` varchar(160) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_brands_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_brands_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `carts`;
CREATE TABLE `carts` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cart_retailer` (`retailer_id`),
  KEY `fk_carts_tenant` (`tenant_id`),
  CONSTRAINT `fk_carts_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_carts_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `cart_items`;
CREATE TABLE `cart_items` (
  `id` char(36) NOT NULL,
  `cart_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `quantity` decimal(14,3) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cart_item` (`cart_id`,`product_id`),
  KEY `fk_ci_product` (`product_id`),
  CONSTRAINT `fk_ci_cart` FOREIGN KEY (`cart_id`) REFERENCES `carts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ci_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `categories`;
CREATE TABLE `categories` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `image_url` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_categories_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `credit_notes`;
CREATE TABLE `credit_notes` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `invoice_id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `credit_note_number` varchar(40) NOT NULL,
  `status` enum('DRAFT','ISSUED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `reason` varchar(500) DEFAULT NULL,
  `idempotency_key` char(36) DEFAULT NULL,
  `request_fingerprint` char(64) DEFAULT NULL,
  `is_inter_state` tinyint(1) NOT NULL DEFAULT 0,
  `place_of_supply` varchar(2) DEFAULT NULL,
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `taxable_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cess_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `round_off` decimal(6,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_by_user_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `finalized_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_credit_notes_number` (`tenant_id`,`credit_note_number`),
  UNIQUE KEY `uq_credit_notes_idempotency` (`tenant_id`,`idempotency_key`),
  KEY `ix_credit_notes_tenant_order` (`tenant_id`,`order_id`),
  KEY `ix_credit_notes_invoice` (`invoice_id`),
  KEY `ix_credit_notes_tenant_retailer` (`tenant_id`,`retailer_id`,`created_at`),
  KEY `ix_credit_notes_tenant_status` (`tenant_id`,`status`,`created_at`),
  KEY `fk_credit_notes_order` (`order_id`),
  KEY `fk_credit_notes_retailer` (`retailer_id`),
  KEY `fk_credit_notes_created_by` (`created_by_user_id`),
  CONSTRAINT `fk_credit_notes_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_credit_notes_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`),
  CONSTRAINT `fk_credit_notes_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_credit_notes_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_credit_notes_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_credit_notes_amounts_non_negative` CHECK (`subtotal` >= 0 and `taxable_amount` >= 0 and `total_amount` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `credit_note_items`;
CREATE TABLE `credit_note_items` (
  `id` char(36) NOT NULL,
  `credit_note_id` char(36) NOT NULL,
  `order_item_id` char(36) NOT NULL,
  `delivery_event_item_id` char(36) DEFAULT NULL,
  `quantity` decimal(14,3) NOT NULL,
  `rate` decimal(14,2) NOT NULL,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL,
  `cess_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `taxable_amount` decimal(14,2) NOT NULL,
  `cgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cess_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_credit_note_items_note` (`credit_note_id`),
  KEY `ix_credit_note_items_order_item` (`order_item_id`),
  KEY `ix_credit_note_items_delivery_item` (`delivery_event_item_id`),
  CONSTRAINT `fk_credit_note_items_delivery_item` FOREIGN KEY (`delivery_event_item_id`) REFERENCES `delivery_event_items` (`id`),
  CONSTRAINT `fk_credit_note_items_note` FOREIGN KEY (`credit_note_id`) REFERENCES `credit_notes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_credit_note_items_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`),
  CONSTRAINT `chk_credit_note_items_quantity_positive` CHECK (`quantity` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `daily_targets`;
CREATE TABLE `daily_targets` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `target_date` date NOT NULL,
  `target_text` text NOT NULL,
  `target_value` decimal(14,3) DEFAULT NULL,
  `assigned_by` char(36) NOT NULL,
  `assigned_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_daily_targets_unique` (`tenant_id`,`sales_executive_id`,`target_date`),
  KEY `ix_daily_targets_exec` (`tenant_id`,`sales_executive_id`),
  KEY `ix_daily_targets_date` (`target_date`),
  KEY `fk_daily_targets_exec` (`sales_executive_id`),
  CONSTRAINT `fk_daily_targets_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_daily_targets_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `delivery_events`;
CREATE TABLE `delivery_events` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `vehicle_plan_id` char(36) NOT NULL,
  `vehicle_plan_stop_id` char(36) NOT NULL,
  `order_id` char(36) DEFAULT NULL,
  `event_type` enum('ARRIVED','DELIVERED','FAILED','SKIPPED') NOT NULL,
  `stop_arrival_flag` tinyint(1) DEFAULT NULL,
  `recorded_by_driver_id` char(36) NOT NULL,
  `recorded_by_user_id` char(36) NOT NULL,
  `idempotency_key` char(36) NOT NULL,
  `request_fingerprint` char(64) NOT NULL,
  `recipient_name` varchar(160) DEFAULT NULL,
  `recipient_phone` varchar(15) DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `photo_exception_flag` tinyint(1) DEFAULT NULL,
  `photo_exception_reason` varchar(200) DEFAULT NULL,
  `signature_exception_flag` tinyint(1) DEFAULT NULL,
  `signature_exception_reason` varchar(200) DEFAULT NULL,
  `failure_reason` varchar(50) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_events_idempotency` (`tenant_id`,`idempotency_key`),
  UNIQUE KEY `uq_delivery_events_stop_arrival` (`vehicle_plan_stop_id`,`stop_arrival_flag`),
  KEY `ix_delivery_events_plan` (`vehicle_plan_id`,`created_at`),
  KEY `ix_delivery_events_order` (`order_id`,`created_at`),
  KEY `ix_delivery_events_stop` (`vehicle_plan_stop_id`,`created_at`),
  KEY `fk_delivery_events_driver` (`recorded_by_driver_id`),
  KEY `fk_delivery_events_user` (`recorded_by_user_id`),
  CONSTRAINT `fk_delivery_events_driver` FOREIGN KEY (`recorded_by_driver_id`) REFERENCES `drivers` (`id`),
  CONSTRAINT `fk_delivery_events_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `fk_delivery_events_plan` FOREIGN KEY (`vehicle_plan_id`) REFERENCES `vehicle_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_delivery_events_stop` FOREIGN KEY (`vehicle_plan_stop_id`) REFERENCES `vehicle_plan_stops` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_delivery_events_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_delivery_events_user` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_delivery_events_type_shape` CHECK (`event_type` = 'ARRIVED' and `order_id` is null and `stop_arrival_flag` = 1 or `event_type` <> 'ARRIVED' and `order_id` is not null and `stop_arrival_flag` is null),
  CONSTRAINT `chk_delivery_events_photo_exception_reason` CHECK (`photo_exception_flag` = 1 and `photo_exception_reason` is not null or coalesce(`photo_exception_flag`,0) = 0 and `photo_exception_reason` is null),
  CONSTRAINT `chk_delivery_events_signature_exception_reason` CHECK (`signature_exception_flag` = 1 and `signature_exception_reason` is not null or coalesce(`signature_exception_flag`,0) = 0 and `signature_exception_reason` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `delivery_event_items`;
CREATE TABLE `delivery_event_items` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `delivery_event_id` char(36) NOT NULL,
  `order_item_id` char(36) NOT NULL,
  `ordered_qty` decimal(14,3) NOT NULL,
  `delivered_qty` decimal(14,3) NOT NULL DEFAULT 0.000,
  `rejected_qty` decimal(14,3) NOT NULL DEFAULT 0.000,
  `rejection_reason` varchar(200) DEFAULT NULL,
  `return_status` enum('NONE','PENDING_RETURN','RETURN_CONFIRMED','WRITTEN_OFF') NOT NULL DEFAULT 'NONE',
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_event_items_event_item` (`delivery_event_id`,`order_item_id`),
  KEY `ix_delivery_event_items_order_item` (`order_item_id`),
  KEY `ix_delivery_event_items_tenant_event` (`tenant_id`,`delivery_event_id`),
  KEY `ix_delivery_event_items_tenant_order_item` (`tenant_id`,`order_item_id`),
  KEY `ix_delivery_event_items_return_status` (`tenant_id`,`return_status`,`created_at`),
  CONSTRAINT `fk_delivery_event_items_event` FOREIGN KEY (`delivery_event_id`) REFERENCES `delivery_events` (`id`),
  CONSTRAINT `fk_delivery_event_items_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`),
  CONSTRAINT `fk_delivery_event_items_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`),
  CONSTRAINT `chk_delivery_event_items_qty_non_negative` CHECK (`delivered_qty` >= 0 and `rejected_qty` >= 0),
  CONSTRAINT `chk_delivery_event_items_qty_within_ordered` CHECK (`delivered_qty` + `rejected_qty` <= `ordered_qty`),
  CONSTRAINT `chk_delivery_event_items_reason_pairing` CHECK (`rejected_qty` > 0 and `rejection_reason` is not null or `rejected_qty` = 0 and `rejection_reason` is null),
  CONSTRAINT `chk_delivery_event_items_return_status_pairing` CHECK (`rejected_qty` = 0 and `return_status` = 'NONE' or `rejected_qty` > 0 and `return_status` <> 'NONE')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `drivers`;
CREATE TABLE `drivers` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `code` varchar(50) NOT NULL,
  `name` varchar(160) NOT NULL,
  `phone` varchar(15) NOT NULL,
  `license_number` varchar(40) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_drivers_tenant_code` (`tenant_id`,`code`),
  UNIQUE KEY `uq_drivers_user` (`user_id`),
  KEY `ix_drivers_tenant_active` (`tenant_id`,`is_active`),
  KEY `ix_drivers_tenant_deleted` (`tenant_id`,`deleted_at`),
  KEY `ix_drivers_phone` (`phone`),
  CONSTRAINT `fk_drivers_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_drivers_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `godowns`;
CREATE TABLE `godowns` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(50) NOT NULL,
  `name` varchar(160) NOT NULL,
  `address` varchar(400) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_godowns_tenant_code` (`tenant_id`,`code`),
  KEY `ix_godowns_tenant_active` (`tenant_id`,`is_active`),
  KEY `ix_godowns_tenant_default` (`tenant_id`,`is_default`),
  CONSTRAINT `fk_godowns_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `incentive_ledger`;
CREATE TABLE `incentive_ledger` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `incentive_rule_id` char(36) DEFAULT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `status` enum('CALCULATED','APPROVED','PAID','CANCELLED') NOT NULL DEFAULT 'CALCULATED',
  `approved_by_id` char(36) DEFAULT NULL,
  `paid_on` datetime(3) DEFAULT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_ledger_exec` (`tenant_id`,`sales_executive_id`,`period_start`),
  KEY `fk_ledger_exec` (`sales_executive_id`),
  KEY `fk_ledger_rule` (`incentive_rule_id`),
  CONSTRAINT `fk_ledger_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ledger_rule` FOREIGN KEY (`incentive_rule_id`) REFERENCES `incentive_rules` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ledger_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `incentive_rules`;
CREATE TABLE `incentive_rules` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `name` varchar(160) NOT NULL,
  `period` enum('DAILY','WEEKLY','MONTHLY','QUARTERLY','YEARLY') NOT NULL DEFAULT 'MONTHLY',
  `metric` enum('WEIGHT_KG','REVENUE','ORDER_COUNT','RETAILER_COUNT','BAG') NOT NULL DEFAULT 'WEIGHT_KG',
  `basis` enum('TARGET_SLAB','PER_KG','PER_UNIT','PER_REVENUE','THRESHOLD','BAG_SLAB') NOT NULL DEFAULT 'TARGET_SLAB',
  `scope` enum('ALL','PRODUCT','CATEGORY','BRAND') NOT NULL DEFAULT 'ALL',
  `product_id` char(36) DEFAULT NULL,
  `category_id` char(36) DEFAULT NULL,
  `brand_id` char(36) DEFAULT NULL,
  `from_percent` decimal(6,2) NOT NULL DEFAULT 0.00,
  `to_percent` decimal(6,2) DEFAULT NULL,
  `incentive_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `rate_per_unit` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `min_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `max_payout` decimal(14,2) DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `valid_from` datetime(3) DEFAULT NULL,
  `valid_until` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_rules_active` (`tenant_id`,`is_active`,`deleted_at`),
  KEY `ix_rules_scope` (`tenant_id`,`scope`),
  KEY `fk_rules_product` (`product_id`),
  KEY `fk_rules_category` (`category_id`),
  KEY `fk_rules_brand` (`brand_id`),
  CONSTRAINT `fk_rules_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rules_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rules_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rules_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `incentive_rule_slabs`;
CREATE TABLE `incentive_rule_slabs` (
  `id` char(36) NOT NULL,
  `incentive_rule_id` char(36) NOT NULL,
  `min_quantity` int(11) NOT NULL,
  `reward_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slab_rule_min` (`incentive_rule_id`,`min_quantity`),
  KEY `ix_slabs_rule` (`incentive_rule_id`),
  CONSTRAINT `fk_slabs_rule` FOREIGN KEY (`incentive_rule_id`) REFERENCES `incentive_rules` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `invoices`;
CREATE TABLE `invoices` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `invoice_number` varchar(40) NOT NULL,
  `invoice_date` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `due_date` datetime(3) DEFAULT NULL,
  `is_inter_state` tinyint(1) NOT NULL DEFAULT 0,
  `place_of_supply` varchar(2) DEFAULT NULL,
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `taxable_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cess_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `round_off` decimal(6,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_order` (`order_id`),
  UNIQUE KEY `uq_invoice_number` (`tenant_id`,`invoice_number`),
  KEY `fk_invoices_retailer` (`retailer_id`),
  CONSTRAINT `fk_invoices_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoices_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_invoices_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` char(36) NOT NULL,
  `identifier` varchar(191) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `successful` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_attempts_identifier` (`identifier`,`created_at`),
  KEY `ix_attempts_ip` (`ip_address`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `type` enum('ORDER_APPROVED','ORDER_DISPATCHED','ORDER_DELIVERED','ORDER_CANCELLED','TARGET_ACHIEVED','LOW_STOCK','GENERAL') NOT NULL DEFAULT 'GENERAL',
  `title` varchar(160) NOT NULL,
  `message` varchar(500) DEFAULT NULL,
  `link_url` varchar(500) DEFAULT NULL,
  `read_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_notif_user` (`user_id`,`read_at`,`created_at`),
  KEY `fk_notif_tenant` (`tenant_id`),
  CONSTRAINT `fk_notif_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `number_sequences`;
CREATE TABLE `number_sequences` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `document_type` enum('PURCHASE_ORDER','INVOICE','DELIVERY_CHALLAN','CREDIT_NOTE','VEHICLE_PLAN') NOT NULL,
  `financial_year` varchar(9) NOT NULL,
  `prefix` varchar(12) NOT NULL,
  `current_value` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_number_sequences` (`tenant_id`,`document_type`,`financial_year`),
  CONSTRAINT `fk_numseq_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `offers`;
CREATE TABLE `offers` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(30) NOT NULL,
  `name` varchar(160) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `type` enum('FLAT_DISCOUNT','PERCENT_DISCOUNT','BUY_X_GET_Y') NOT NULL,
  `value` decimal(14,2) NOT NULL DEFAULT 0.00,
  `buy_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `free_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `min_order_value` decimal(14,2) NOT NULL DEFAULT 0.00,
  `valid_from` datetime(3) DEFAULT NULL,
  `valid_until` datetime(3) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_offers_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_offers_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `offer_products`;
CREATE TABLE `offer_products` (
  `id` char(36) NOT NULL,
  `offer_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_offer_product` (`offer_id`,`product_id`),
  KEY `fk_op_product` (`product_id`),
  CONSTRAINT `fk_op_offer` FOREIGN KEY (`offer_id`) REFERENCES `offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_op_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `orders`;
CREATE TABLE `orders` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `sales_executive_id` char(36) DEFAULT NULL,
  `placed_by_user_id` char(36) NOT NULL,
  `approved_by_user_id` char(36) DEFAULT NULL,
  `delivery_address_id` char(36) DEFAULT NULL,
  `order_number` varchar(40) NOT NULL,
  `status` enum('PENDING','APPROVED','PACKED','DISPATCHED','OUT_FOR_DELIVERY','DELIVERED','CANCELLED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `source` enum('SALES_EXECUTIVE','RETAILER_DIRECT','ADMIN') NOT NULL DEFAULT 'SALES_EXECUTIVE',
  `order_date` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `expected_date` datetime(3) DEFAULT NULL,
  `approved_at` datetime(3) DEFAULT NULL,
  `dispatched_at` datetime(3) DEFAULT NULL,
  `delivered_at` datetime(3) DEFAULT NULL,
  `cancelled_at` datetime(3) DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `taxable_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cess_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `round_off` decimal(6,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_weight_kg` decimal(14,3) NOT NULL DEFAULT 0.000,
  `total_volume_ltr` decimal(14,3) NOT NULL DEFAULT 0.000,
  `total_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `item_count` int(11) NOT NULL DEFAULT 0,
  `payment_status` enum('UNPAID','PARTIAL','PAID') NOT NULL DEFAULT 'UNPAID',
  `paid_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `notes` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_number` (`tenant_id`,`order_number`),
  KEY `ix_orders_status` (`tenant_id`,`status`,`order_date`),
  KEY `ix_orders_retailer` (`tenant_id`,`retailer_id`,`order_date`),
  KEY `ix_orders_exec` (`tenant_id`,`sales_executive_id`,`order_date`),
  KEY `ix_orders_date` (`tenant_id`,`order_date`),
  KEY `ix_orders_approved` (`tenant_id`,`approved_at`),
  KEY `ix_orders_delivered` (`tenant_id`,`delivered_at`),
  KEY `fk_orders_retailer` (`retailer_id`),
  KEY `fk_orders_exec` (`sales_executive_id`),
  KEY `fk_orders_placedby` (`placed_by_user_id`),
  KEY `fk_orders_approvedby` (`approved_by_user_id`),
  KEY `fk_orders_address` (`delivery_address_id`),
  CONSTRAINT `fk_orders_address` FOREIGN KEY (`delivery_address_id`) REFERENCES `retailer_addresses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_orders_approvedby` FOREIGN KEY (`approved_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_orders_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_orders_placedby` FOREIGN KEY (`placed_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_orders_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_orders_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `order_items`;
CREATE TABLE `order_items` (
  `id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `product_name` varchar(200) NOT NULL,
  `sku` varchar(50) NOT NULL,
  `hsn_code` varchar(8) DEFAULT NULL,
  `unit_code` varchar(10) NOT NULL,
  `quantity` decimal(14,3) NOT NULL,
  `unit_price` decimal(14,2) NOT NULL,
  `mrp` decimal(14,2) NOT NULL,
  `discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL,
  `cess_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `taxable_amount` decimal(14,2) NOT NULL,
  `cgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `sgst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cess_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL,
  `weight_kg` decimal(14,3) NOT NULL DEFAULT 0.000,
  `volume_ltr` decimal(14,3) NOT NULL DEFAULT 0.000,
  `is_free_item` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `bag_size_kg` decimal(12,3) DEFAULT NULL,
  `bag_size_pieces` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_items_order` (`order_id`),
  KEY `ix_items_product` (`product_id`),
  CONSTRAINT `fk_items_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `order_rate_change_requests`;
CREATE TABLE `order_rate_change_requests` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `order_item_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `original_rate` decimal(14,2) NOT NULL,
  `requested_rate` decimal(14,2) NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `requested_at` datetime(3) NOT NULL,
  `decided_by_id` char(36) DEFAULT NULL,
  `decided_at` datetime(3) DEFAULT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_orr_tenant_status` (`tenant_id`,`status`),
  KEY `ix_orr_order` (`order_id`),
  KEY `ix_orr_item` (`order_item_id`),
  KEY `fk_orr_product` (`product_id`),
  KEY `fk_orr_exec` (`sales_executive_id`),
  KEY `fk_orr_decided_by` (`decided_by_id`),
  CONSTRAINT `fk_orr_decided_by` FOREIGN KEY (`decided_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_orr_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_orr_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_orr_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_orr_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_orr_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `order_status_history`;
CREATE TABLE `order_status_history` (
  `id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `changed_by_user_id` char(36) DEFAULT NULL,
  `from_status` varchar(30) DEFAULT NULL,
  `to_status` varchar(30) NOT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_history_order` (`order_id`,`created_at`),
  KEY `fk_history_user` (`changed_by_user_id`),
  CONSTRAINT `fk_history_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_history_user` FOREIGN KEY (`changed_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `partial_delivery_closures`;
CREATE TABLE `partial_delivery_closures` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `order_item_id` char(36) NOT NULL,
  `qty` decimal(14,3) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `source_vehicle_plan_id` char(36) DEFAULT NULL,
  `source_delivery_event_id` char(36) DEFAULT NULL,
  `source_delivery_event_item_id` char(36) DEFAULT NULL,
  `actor_user_id` char(36) NOT NULL,
  `remaining_before` decimal(14,3) NOT NULL,
  `remaining_after` decimal(14,3) NOT NULL,
  `idempotency_key` char(36) NOT NULL,
  `request_fingerprint` char(64) NOT NULL,
  `reversed_at` datetime(3) DEFAULT NULL,
  `reversed_by_user_id` char(36) DEFAULT NULL,
  `reversal_reason` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pdc_idempotency` (`tenant_id`,`idempotency_key`),
  KEY `ix_pdc_tenant_order_item` (`tenant_id`,`order_item_id`),
  KEY `ix_pdc_tenant_order` (`tenant_id`,`order_id`,`created_at`),
  KEY `ix_pdc_source_plan` (`source_vehicle_plan_id`),
  KEY `ix_pdc_source_event` (`source_delivery_event_id`),
  KEY `ix_pdc_source_event_item` (`source_delivery_event_item_id`),
  KEY `ix_pdc_tenant_reversed` (`tenant_id`,`reversed_at`),
  KEY `fk_pdc_order` (`order_id`),
  KEY `fk_pdc_order_item` (`order_item_id`),
  KEY `fk_pdc_actor` (`actor_user_id`),
  KEY `fk_pdc_reversed_by` (`reversed_by_user_id`),
  CONSTRAINT `fk_pdc_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_pdc_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `fk_pdc_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`),
  CONSTRAINT `fk_pdc_reversed_by` FOREIGN KEY (`reversed_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_pdc_source_event` FOREIGN KEY (`source_delivery_event_id`) REFERENCES `delivery_events` (`id`),
  CONSTRAINT `fk_pdc_source_event_item` FOREIGN KEY (`source_delivery_event_item_id`) REFERENCES `delivery_event_items` (`id`),
  CONSTRAINT `fk_pdc_source_plan` FOREIGN KEY (`source_vehicle_plan_id`) REFERENCES `vehicle_plans` (`id`),
  CONSTRAINT `fk_pdc_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`),
  CONSTRAINT `chk_pdc_qty_positive` CHECK (`qty` > 0),
  CONSTRAINT `chk_pdc_remaining_non_negative` CHECK (`remaining_before` >= 0 and `remaining_after` >= 0),
  CONSTRAINT `chk_pdc_remaining_decreases` CHECK (`remaining_after` <= `remaining_before`),
  CONSTRAINT `chk_pdc_reversal_pairing` CHECK (`reversed_at` is null and `reversed_by_user_id` is null and `reversal_reason` is null or `reversed_at` is not null and `reversed_by_user_id` is not null and `reversal_reason` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `password_reset_tokens`;
CREATE TABLE `password_reset_tokens` (
  `id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reset_hash` (`token_hash`),
  KEY `fk_reset_user` (`user_id`),
  CONSTRAINT `fk_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `payments`;
CREATE TABLE `payments` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `order_id` char(36) DEFAULT NULL,
  `retailer_id` char(36) NOT NULL,
  `received_by_id` char(36) DEFAULT NULL,
  `amount` decimal(14,2) NOT NULL,
  `method` enum('CASH','UPI','CHEQUE','BANK_TRANSFER','CREDIT') NOT NULL DEFAULT 'CASH',
  `reference` varchar(120) DEFAULT NULL,
  `paid_on` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `notes` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `idempotency_key` varchar(64) DEFAULT NULL,
  `reversed_at` datetime(3) DEFAULT NULL,
  `reversed_by_id` char(36) DEFAULT NULL,
  `reversal_reason` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payments_idempotency` (`tenant_id`,`idempotency_key`),
  KEY `ix_payments_retailer` (`tenant_id`,`retailer_id`,`paid_on`),
  KEY `fk_payments_order` (`order_id`),
  KEY `fk_payments_retailer` (`retailer_id`),
  KEY `ix_payments_tenant_order` (`tenant_id`,`order_id`),
  KEY `ix_payments_received_by` (`tenant_id`,`received_by_id`,`paid_on`),
  CONSTRAINT `fk_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payments_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_payments_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `pod_evidence`;
CREATE TABLE `pod_evidence` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `delivery_event_id` char(36) DEFAULT NULL,
  `order_id` char(36) NOT NULL,
  `evidence_type` enum('DELIVERY_PHOTO','SIGNATURE','EXCEPTION_PHOTO') NOT NULL,
  `status` enum('PENDING_UPLOAD','STAGED','ATTACHED') NOT NULL DEFAULT 'PENDING_UPLOAD',
  `upload_token` char(36) NOT NULL,
  `request_fingerprint` char(64) NOT NULL,
  `storage_key` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `byte_size` int(10) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `active_signature_event_id` char(36) DEFAULT NULL,
  `uploaded_by_user_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `attached_at` datetime(3) DEFAULT NULL,
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pod_evidence_upload_token` (`tenant_id`,`upload_token`),
  UNIQUE KEY `uq_pod_evidence_active_signature` (`active_signature_event_id`),
  KEY `ix_pod_evidence_event` (`delivery_event_id`,`evidence_type`),
  KEY `ix_pod_evidence_order` (`order_id`,`created_at`),
  KEY `ix_pod_evidence_status` (`status`,`created_at`),
  KEY `fk_pod_evidence_user` (`uploaded_by_user_id`),
  CONSTRAINT `fk_pod_evidence_event` FOREIGN KEY (`delivery_event_id`) REFERENCES `delivery_events` (`id`),
  CONSTRAINT `fk_pod_evidence_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `fk_pod_evidence_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`),
  CONSTRAINT `fk_pod_evidence_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `price_lists`;
CREATE TABLE `price_lists` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_price_lists_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_price_lists_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `price_list_items`;
CREATE TABLE `price_list_items` (
  `id` char(36) NOT NULL,
  `price_list_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `price` decimal(14,2) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_price_list_item` (`price_list_id`,`product_id`),
  KEY `fk_pli_product` (`product_id`),
  CONSTRAINT `fk_pli_list` FOREIGN KEY (`price_list_id`) REFERENCES `price_lists` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pli_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `products`;
CREATE TABLE `products` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sku` varchar(50) NOT NULL,
  `name` varchar(200) NOT NULL,
  `description` varchar(2000) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `barcode` varchar(50) DEFAULT NULL,
  `hsn_code` varchar(8) DEFAULT NULL,
  `category_id` char(36) DEFAULT NULL,
  `brand_id` char(36) DEFAULT NULL,
  `unit_id` char(36) NOT NULL,
  `tax_rate_id` char(36) NOT NULL,
  `mrp` decimal(14,2) NOT NULL DEFAULT 0.00,
  `distributor_price` decimal(14,2) NOT NULL DEFAULT 0.00,
  `retailer_price` decimal(14,2) NOT NULL DEFAULT 0.00,
  `purchase_price` decimal(14,2) NOT NULL DEFAULT 0.00,
  `is_tax_inclusive` tinyint(1) NOT NULL DEFAULT 1,
  `weight_kg` decimal(12,3) NOT NULL DEFAULT 0.000,
  `volume_ltr` decimal(12,3) NOT NULL DEFAULT 0.000,
  `pack_size` int(11) NOT NULL DEFAULT 1,
  `min_order_qty` decimal(14,3) NOT NULL DEFAULT 1.000,
  `stock_qty` decimal(14,3) NOT NULL DEFAULT 0.000,
  `reorder_level` decimal(14,3) NOT NULL DEFAULT 0.000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  `bag_size_kg` decimal(12,3) DEFAULT NULL,
  `bag_size_pieces` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku` (`tenant_id`,`sku`),
  KEY `ix_products_category` (`tenant_id`,`category_id`,`is_active`),
  KEY `ix_products_brand` (`tenant_id`,`brand_id`,`is_active`),
  KEY `ix_products_active` (`tenant_id`,`is_active`,`deleted_at`),
  KEY `fk_products_category` (`category_id`),
  KEY `fk_products_brand` (`brand_id`),
  KEY `fk_products_unit` (`unit_id`),
  KEY `fk_products_tax` (`tax_rate_id`),
  CONSTRAINT `fk_products_brand` FOREIGN KEY (`brand_id`) REFERENCES `brands` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_products_tax` FOREIGN KEY (`tax_rate_id`) REFERENCES `tax_rates` (`id`),
  CONSTRAINT `fk_products_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_products_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `refresh_tokens`;
CREATE TABLE `refresh_tokens` (
  `id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `session_id` char(36) DEFAULT NULL,
  `expires_at` datetime(3) NOT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_refresh_hash` (`token_hash`),
  KEY `ix_refresh_user` (`user_id`,`expires_at`),
  KEY `ix_refresh_session` (`session_id`,`revoked_at`),
  CONSTRAINT `fk_refresh_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `retailers`;
CREATE TABLE `retailers` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `sales_executive_id` char(36) DEFAULT NULL,
  `route_id` char(36) DEFAULT NULL,
  `price_list_id` char(36) DEFAULT NULL,
  `code` varchar(30) NOT NULL,
  `shop_name` varchar(200) NOT NULL,
  `owner_name` varchar(160) DEFAULT NULL,
  `phone` varchar(15) DEFAULT NULL,
  `alt_phone` varchar(15) DEFAULT NULL,
  `email` varchar(191) DEFAULT NULL,
  `gstin` varchar(15) DEFAULT NULL,
  `pan` varchar(10) DEFAULT NULL,
  `fssai_number` varchar(20) DEFAULT NULL,
  `shop_type` varchar(40) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `credit_limit` decimal(14,2) NOT NULL DEFAULT 0.00,
  `credit_days` int(11) NOT NULL DEFAULT 0,
  `outstanding_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `opening_balance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `payment_terms` varchar(120) DEFAULT NULL,
  `allow_direct_ordering` tinyint(1) NOT NULL DEFAULT 0,
  `onboarded_on` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_retailers_code` (`tenant_id`,`code`),
  UNIQUE KEY `uq_retailers_user` (`user_id`),
  KEY `ix_retailers_exec` (`tenant_id`,`sales_executive_id`,`is_active`),
  KEY `ix_retailers_route` (`tenant_id`,`route_id`,`is_active`),
  KEY `fk_retailers_exec` (`sales_executive_id`),
  KEY `fk_retailers_route` (`route_id`),
  KEY `fk_retailers_pricelist` (`price_list_id`),
  CONSTRAINT `fk_retailers_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_retailers_pricelist` FOREIGN KEY (`price_list_id`) REFERENCES `price_lists` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_retailers_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_retailers_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_retailers_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `retailer_addresses`;
CREATE TABLE `retailer_addresses` (
  `id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `label` varchar(60) DEFAULT NULL,
  `address_line1` varchar(191) NOT NULL,
  `address_line2` varchar(191) DEFAULT NULL,
  `city` varchar(80) DEFAULT NULL,
  `state_code` varchar(2) DEFAULT NULL,
  `pincode` varchar(6) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `accuracy` decimal(10,2) DEFAULT NULL,
  `location_captured_at` datetime(3) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_addresses_retailer` (`retailer_id`,`is_default`),
  CONSTRAINT `fk_addresses_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `routes`;
CREATE TABLE `routes` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `area_id` char(36) DEFAULT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(120) NOT NULL,
  `visit_day` tinyint(4) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_routes_code` (`tenant_id`,`code`),
  KEY `ix_routes_area` (`tenant_id`,`area_id`),
  KEY `fk_routes_area` (`area_id`),
  CONSTRAINT `fk_routes_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_routes_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sales_executives`;
CREATE TABLE `sales_executives` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `employee_code` varchar(30) NOT NULL,
  `designation` varchar(80) DEFAULT NULL,
  `reports_to_id` char(36) DEFAULT NULL,
  `joined_on` date DEFAULT NULL,
  `monthly_target` decimal(14,3) NOT NULL DEFAULT 0.000,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exec_code` (`tenant_id`,`employee_code`),
  UNIQUE KEY `uq_exec_user` (`user_id`),
  KEY `ix_exec_active` (`tenant_id`,`is_active`,`deleted_at`),
  KEY `fk_exec_reports_to` (`reports_to_id`),
  CONSTRAINT `fk_exec_reports_to` FOREIGN KEY (`reports_to_id`) REFERENCES `sales_executives` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_exec_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_exec_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sales_executive_areas`;
CREATE TABLE `sales_executive_areas` (
  `id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `area_id` char(36) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exec_area` (`sales_executive_id`,`area_id`),
  KEY `fk_ea_area` (`area_id`),
  CONSTRAINT `fk_ea_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ea_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sales_executive_routes`;
CREATE TABLE `sales_executive_routes` (
  `id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `route_id` char(36) NOT NULL,
  `weekday` tinyint(4) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exec_route_day` (`sales_executive_id`,`route_id`,`weekday`),
  KEY `fk_er_route` (`route_id`),
  CONSTRAINT `fk_er_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_er_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `key` varchar(100) NOT NULL,
  `value` text DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_settings` (`tenant_id`,`key`),
  CONSTRAINT `fk_settings_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `stock_movements`;
CREATE TABLE `stock_movements` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `product_id` char(36) NOT NULL,
  `order_id` char(36) DEFAULT NULL,
  `type` enum('PURCHASE','SALE','RETURN','ADJUSTMENT','DAMAGE') NOT NULL,
  `quantity` decimal(14,3) NOT NULL,
  `balance_after` decimal(14,3) NOT NULL,
  `reference` varchar(120) DEFAULT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `created_by_user_id` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  KEY `ix_stock_product` (`tenant_id`,`product_id`,`created_at`),
  KEY `ix_stock_order` (`order_id`),
  KEY `fk_stock_product` (`product_id`),
  KEY `fk_stock_user` (`created_by_user_id`),
  CONSTRAINT `fk_stock_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_stock_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_stock_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_stock_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `targets`;
CREATE TABLE `targets` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `sales_executive_id` char(36) NOT NULL,
  `period` enum('DAILY','WEEKLY','MONTHLY','QUARTERLY','YEARLY') NOT NULL,
  `metric` enum('WEIGHT_KG','REVENUE','ORDER_COUNT','RETAILER_COUNT') NOT NULL DEFAULT 'WEIGHT_KG',
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `target_value` decimal(14,3) NOT NULL,
  `achieved_value` decimal(14,3) NOT NULL DEFAULT 0.000,
  `incentive_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_target` (`sales_executive_id`,`period`,`metric`,`period_start`),
  KEY `ix_targets_period` (`tenant_id`,`period_start`,`period_end`),
  CONSTRAINT `fk_targets_exec` FOREIGN KEY (`sales_executive_id`) REFERENCES `sales_executives` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_targets_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tax_rates`;
CREATE TABLE `tax_rates` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `name` varchar(60) NOT NULL,
  `rate` decimal(5,2) NOT NULL,
  `cess_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  `alive_key` char(36) GENERATED ALWAYS AS (concat(ifnull(cast(`deleted_at` as char charset utf8mb4),''))) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tax_rates_rate` (`tenant_id`,`rate`,`alive_key`),
  KEY `ix_tax_rates_tenant` (`tenant_id`),
  CONSTRAINT `fk_tax_rates_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `tenants`;
CREATE TABLE `tenants` (
  `id` char(36) NOT NULL,
  `name` varchar(160) NOT NULL,
  `slug` varchar(80) NOT NULL,
  `legal_name` varchar(200) DEFAULT NULL,
  `gstin` varchar(15) DEFAULT NULL,
  `pan` varchar(10) DEFAULT NULL,
  `state_code` varchar(2) NOT NULL DEFAULT '27',
  `email` varchar(191) DEFAULT NULL,
  `phone` varchar(15) DEFAULT NULL,
  `address_line1` varchar(191) DEFAULT NULL,
  `address_line2` varchar(191) DEFAULT NULL,
  `city` varchar(80) DEFAULT NULL,
  `pincode` varchar(6) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'INR',
  `timezone` varchar(50) NOT NULL DEFAULT 'Asia/Kolkata',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenants_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `units`;
CREATE TABLE `units` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(10) NOT NULL,
  `name` varchar(60) NOT NULL,
  `decimal_places` tinyint(4) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_units_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_units_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `name` varchar(160) NOT NULL,
  `email` varchar(191) DEFAULT NULL,
  `phone` varchar(15) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('SUPER_ADMIN','SALES_EXECUTIVE','RETAILER','DRIVER') NOT NULL,
  `status` enum('ACTIVE','SUSPENDED','INVITED') NOT NULL DEFAULT 'ACTIVE',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `last_login_at` datetime(3) DEFAULT NULL,
  `avatar_url` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_tenant_email` (`tenant_id`,`email`),
  UNIQUE KEY `uq_users_tenant_phone` (`tenant_id`,`phone`),
  KEY `ix_users_role` (`tenant_id`,`role`,`status`),
  KEY `ix_users_deleted` (`tenant_id`,`deleted_at`),
  CONSTRAINT `fk_users_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vehicles`;
CREATE TABLE `vehicles` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `code` varchar(50) NOT NULL,
  `registration_number` varchar(40) NOT NULL,
  `vehicle_type` varchar(40) DEFAULT NULL,
  `max_weight_kg` decimal(14,3) NOT NULL DEFAULT 0.000,
  `max_volume_ltr` decimal(14,3) NOT NULL DEFAULT 0.000,
  `default_driver_name` varchar(160) DEFAULT NULL,
  `default_driver_phone` varchar(15) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vehicles_tenant_code` (`tenant_id`,`code`),
  UNIQUE KEY `uq_vehicles_tenant_reg` (`tenant_id`,`registration_number`),
  KEY `ix_vehicles_tenant` (`tenant_id`),
  CONSTRAINT `fk_vehicles_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vehicle_plans`;
CREATE TABLE `vehicle_plans` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `plan_number` varchar(40) NOT NULL,
  `plan_date` date NOT NULL,
  `vehicle_id` char(36) NOT NULL,
  `driver_name` varchar(160) NOT NULL,
  `driver_phone` varchar(15) NOT NULL,
  `driver_id` char(36) DEFAULT NULL,
  `vehicle_registration_number` varchar(20) NOT NULL,
  `vehicle_type` varchar(40) DEFAULT NULL,
  `vehicle_max_weight_kg` decimal(14,3) NOT NULL DEFAULT 0.000,
  `vehicle_max_volume_ltr` decimal(14,3) NOT NULL DEFAULT 0.000,
  `primary_route_id` char(36) DEFAULT NULL,
  `primary_area_id` char(36) DEFAULT NULL,
  `godown_id` char(36) DEFAULT NULL,
  `dispatch_location_name` varchar(160) DEFAULT NULL,
  `dispatch_address` varchar(400) DEFAULT NULL,
  `dispatch_latitude` decimal(10,7) DEFAULT NULL,
  `dispatch_longitude` decimal(10,7) DEFAULT NULL,
  `status` enum('DRAFT','PLANNED','DISPATCHED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  `notes` varchar(1000) DEFAULT NULL,
  `created_by_user_id` char(36) NOT NULL,
  `planned_at` datetime(3) DEFAULT NULL,
  `dispatched_at` datetime(3) DEFAULT NULL,
  `completed_at` datetime(3) DEFAULT NULL,
  `completed_by_user_id` char(36) DEFAULT NULL,
  `completion_notes` varchar(1000) DEFAULT NULL,
  `completion_snapshot` longtext DEFAULT NULL,
  `cancelled_at` datetime(3) DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  `deleted_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vplans_tenant_number` (`tenant_id`,`plan_number`),
  KEY `ix_vplans_tenant` (`tenant_id`),
  KEY `ix_vplans_vehicle` (`vehicle_id`),
  KEY `ix_vplans_route` (`primary_route_id`),
  KEY `ix_vplans_area` (`primary_area_id`),
  KEY `ix_vplans_status_date` (`tenant_id`,`status`,`plan_date`),
  KEY `fk_vplans_creator` (`created_by_user_id`),
  KEY `ix_vplans_tenant_driver` (`tenant_id`,`driver_id`),
  KEY `fk_vplans_driver` (`driver_id`),
  KEY `ix_vplans_tenant_godown` (`tenant_id`,`godown_id`),
  KEY `fk_vplans_godown` (`godown_id`),
  KEY `fk_vehicle_plans_completed_by` (`completed_by_user_id`),
  CONSTRAINT `fk_vehicle_plans_completed_by` FOREIGN KEY (`completed_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_vplans_area` FOREIGN KEY (`primary_area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vplans_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_vplans_driver` FOREIGN KEY (`driver_id`) REFERENCES `drivers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vplans_godown` FOREIGN KEY (`godown_id`) REFERENCES `godowns` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vplans_route` FOREIGN KEY (`primary_route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vplans_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vplans_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vehicle_plan_orders`;
CREATE TABLE `vehicle_plan_orders` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `vehicle_plan_id` char(36) NOT NULL,
  `order_id` char(36) NOT NULL,
  `sequence_no` int(11) NOT NULL DEFAULT 0,
  `route_id` char(36) DEFAULT NULL,
  `route_name` varchar(120) DEFAULT NULL,
  `area_id` char(36) DEFAULT NULL,
  `area_name` varchar(120) DEFAULT NULL,
  `retailer_id` char(36) NOT NULL,
  `vehicle_plan_stop_id` char(36) DEFAULT NULL,
  `retailer_name` varchar(200) NOT NULL,
  `retailer_code` varchar(30) NOT NULL,
  `delivery_address` varchar(400) DEFAULT NULL,
  `removed_at` datetime(3) DEFAULT NULL,
  `active_order_id` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vpo_plan_order` (`vehicle_plan_id`,`order_id`),
  UNIQUE KEY `uq_vpo_active_order` (`tenant_id`,`active_order_id`),
  KEY `ix_vpo_order` (`order_id`),
  KEY `ix_vpo_plan_seq` (`vehicle_plan_id`,`sequence_no`),
  KEY `fk_vpo_retailer` (`retailer_id`),
  KEY `ix_vpo_stop` (`vehicle_plan_stop_id`),
  CONSTRAINT `fk_vpo_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `fk_vpo_plan` FOREIGN KEY (`vehicle_plan_id`) REFERENCES `vehicle_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vpo_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_vpo_stop` FOREIGN KEY (`vehicle_plan_stop_id`) REFERENCES `vehicle_plan_stops` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vpo_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_vpo_active_assignment` CHECK (`removed_at` is null and `active_order_id` is not null and `active_order_id` = `order_id` or `removed_at` is not null and `active_order_id` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `vehicle_plan_stops`;
CREATE TABLE `vehicle_plan_stops` (
  `id` char(36) NOT NULL,
  `tenant_id` char(36) NOT NULL,
  `vehicle_plan_id` char(36) NOT NULL,
  `retailer_id` char(36) NOT NULL,
  `delivery_address_id` char(36) DEFAULT NULL,
  `stop_key` char(36) NOT NULL,
  `sequence_no` int(11) NOT NULL DEFAULT 0,
  `retailer_name` varchar(200) NOT NULL,
  `retailer_code` varchar(30) NOT NULL,
  `delivery_address` varchar(400) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT current_timestamp(3),
  `updated_at` datetime(3) NOT NULL DEFAULT current_timestamp(3) ON UPDATE current_timestamp(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vps_plan_stop_key` (`vehicle_plan_id`,`stop_key`),
  KEY `ix_vps_tenant_plan_seq` (`tenant_id`,`vehicle_plan_id`,`sequence_no`),
  KEY `ix_vps_retailer` (`retailer_id`),
  KEY `ix_vps_address` (`delivery_address_id`),
  CONSTRAINT `fk_vps_address` FOREIGN KEY (`delivery_address_id`) REFERENCES `retailer_addresses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_vps_plan` FOREIGN KEY (`vehicle_plan_id`) REFERENCES `vehicle_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vps_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `retailers` (`id`),
  CONSTRAINT `fk_vps_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS=1;
-- views: 0
-- triggers: 0
-- routines: 0
-- tables: 54
