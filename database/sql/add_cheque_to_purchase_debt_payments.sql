-- تسویه نسیه با چک (یک چک می‌تواند چند فاکتور را پوشش دهد)
ALTER TABLE `purchase_debt_payments`
  ADD COLUMN `cheque_id` BIGINT UNSIGNED NULL AFTER `shop_account_id`,
  ADD COLUMN `cheque_amount` DECIMAL(15, 2) NOT NULL DEFAULT 0 AFTER `cash_amount`,
  ADD INDEX `purchase_debt_payments_cheque_id_index` (`cheque_id`);
