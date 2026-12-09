-- گروه‌بندی پرداخت تجمعی نسیه (یک مبلغ روی چند فاکتور از قدیمی به جدید)
-- فقط اگر ستون وجود ندارد اجرا کنید (دوباره‌اجرایی خطا می‌دهد).
-- بررسی سریع:
--   SHOW COLUMNS FROM purchase_debt_payments LIKE 'settlement_batch_id';
ALTER TABLE `purchase_debt_payments`
  ADD COLUMN `settlement_batch_id` VARCHAR(36) NULL AFTER `note`,
  ADD INDEX `purchase_debt_payments_settlement_batch_id_index` (`settlement_batch_id`);
