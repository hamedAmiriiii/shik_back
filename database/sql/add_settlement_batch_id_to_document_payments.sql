-- گروه‌بندی پرداخت تجمعی بدهی ذینفع (پرداخت بدهی جمعی چند فاکتور)
-- فقط اگر ستون وجود ندارد اجرا کنید.
--   SHOW COLUMNS FROM document_payments LIKE 'settlement_batch_id';
ALTER TABLE `document_payments`
  ADD COLUMN `settlement_batch_id` VARCHAR(36) NULL AFTER `sort_order`,
  ADD INDEX `document_payments_settlement_batch_id_index` (`settlement_batch_id`);
