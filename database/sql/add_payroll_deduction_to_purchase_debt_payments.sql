-- تسویه نسیه مشتری از طریق کسر از حقوق کارمند (تهاتر بدون ورود نقد/کارت به صندوق)
ALTER TABLE `purchase_debt_payments`
  ADD COLUMN `employee_payroll_item_id` BIGINT UNSIGNED NULL AFTER `cheque_id`,
  ADD COLUMN `payroll_deduction_amount` DECIMAL(15, 2) NOT NULL DEFAULT 0 AFTER `cheque_amount`,
  ADD INDEX `purchase_debt_payments_payroll_item_idx` (`employee_payroll_item_id`);
