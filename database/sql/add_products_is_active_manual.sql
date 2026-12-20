-- غیرفعال‌سازی کالا (از فروش/صندوق پنهان؛ در لیست ادمین می‌ماند)
-- معادل migration: 2026_12_20_120000_add_is_active_to_products_table

ALTER TABLE `products`
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `atelier_id`,
  ADD INDEX `products_is_active_index` (`is_active`);

-- بررسی:
-- SHOW COLUMNS FROM `products` LIKE 'is_active';
