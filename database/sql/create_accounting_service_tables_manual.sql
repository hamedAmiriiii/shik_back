-- قرارداد خدمات حسابداری فروشگاه
-- معادل migration 2026_12_12_180000_create_accounting_service_tables

CREATE TABLE IF NOT EXISTS `accounting_service_addons` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `price_rial` bigint unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounting_service_offers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `atelier_id` bigint unsigned NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'requested',
  `base_fee_rial` bigint unsigned DEFAULT NULL,
  `service_starts_on` date DEFAULT NULL,
  `service_ends_on` date DEFAULT NULL,
  `payment_day` tinyint unsigned NOT NULL DEFAULT 24,
  `contract_number` int unsigned DEFAULT NULL,
  `employer_name` varchar(255) DEFAULT NULL,
  `employer_national_id` varchar(20) DEFAULT NULL,
  `employer_address` varchar(255) DEFAULT NULL,
  `employer_phone` varchar(20) DEFAULT NULL,
  `admin_note` text,
  `requested_at` timestamp NULL DEFAULT NULL,
  `configured_at` timestamp NULL DEFAULT NULL,
  `requested_by_user_id` bigint unsigned DEFAULT NULL,
  `configured_by_user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_service_offers_atelier_id_index` (`atelier_id`),
  KEY `accounting_service_offers_status_index` (`status`),
  UNIQUE KEY `accounting_service_offers_contract_number_unique` (`contract_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounting_service_offer_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `offer_id` bigint unsigned NOT NULL,
  `addon_id` bigint unsigned DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `price_rial` bigint unsigned NOT NULL DEFAULT 0,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_service_offer_items_offer_id_index` (`offer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounting_service_contracts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `atelier_id` bigint unsigned NOT NULL,
  `offer_id` bigint unsigned NOT NULL,
  `contract_number` int unsigned NOT NULL,
  `contract_version` varchar(20) NOT NULL DEFAULT '1',
  `monthly_fee_rial` bigint unsigned NOT NULL,
  `service_starts_on` date NOT NULL,
  `service_ends_on` date DEFAULT NULL,
  `payment_day` tinyint unsigned NOT NULL DEFAULT 24,
  `snapshot` json DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `method` varchar(32) NOT NULL DEFAULT 'sms_otp',
  `ip` varchar(64) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `signed_at` timestamp NULL DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_service_contracts_atelier_id_index` (`atelier_id`),
  UNIQUE KEY `accounting_service_contracts_offer_id_unique` (`offer_id`),
  UNIQUE KEY `accounting_service_contracts_contract_number_unique` (`contract_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounting_service_invoices` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `atelier_id` bigint unsigned NOT NULL,
  `contract_id` bigint unsigned NOT NULL,
  `period_key` varchar(16) NOT NULL,
  `period_label` varchar(64) DEFAULT NULL,
  `amount_rial` bigint unsigned NOT NULL,
  `due_on` date DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'unpaid',
  `gateway_payment_id` bigint unsigned DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_service_invoices_atelier_id_index` (`atelier_id`),
  KEY `accounting_service_invoices_status_index` (`status`),
  UNIQUE KEY `accounting_service_invoices_contract_period_unique` (`contract_id`, `period_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
