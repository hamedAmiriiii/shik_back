-- ورود/خروج پول افزایش یا کاهش سرمایه شرکا — same as migration 2026_12_24_132000_create_shop_partner_capital_movements_table.

CREATE TABLE IF NOT EXISTS `shop_partner_capital_movements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `atelier_id` BIGINT UNSIGNED NOT NULL,
  `partner_id` BIGINT UNSIGNED NULL,
  `partner_name` VARCHAR(255) NOT NULL,
  `shop_account_id` BIGINT UNSIGNED NOT NULL,
  `direction` VARCHAR(8) NOT NULL,
  `amount` DECIMAL(15, 2) NOT NULL,
  `capital_before` DECIMAL(15, 2) NOT NULL DEFAULT 0,
  `capital_after` DECIMAL(15, 2) NOT NULL DEFAULT 0,
  `occurred_on` DATE NOT NULL,
  `user_name` VARCHAR(255) NULL,
  `notes` VARCHAR(2000) NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `shop_partner_capital_movements_atelier_id_occurred_on_index` (`atelier_id`, `occurred_on`),
  KEY `shop_partner_capital_movements_shop_account_id_occurred_on_index` (`shop_account_id`, `occurred_on`),
  KEY `shop_partner_capital_movements_partner_id_index` (`partner_id`),
  CONSTRAINT `shop_partner_capital_movements_atelier_id_foreign`
    FOREIGN KEY (`atelier_id`) REFERENCES `ateliers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
