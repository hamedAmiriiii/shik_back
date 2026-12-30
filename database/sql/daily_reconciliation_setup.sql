-- MySQL / phpMyAdmin. Select the application database and run daily_reconciliation_check.sql first.
-- For a partial installation skip each ALTER whose column already exists. Do not rerun both blindly.
-- Use this file instead of the three individual scripts or migrations.

CREATE TABLE IF NOT EXISTS daily_shop_balance_checks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    atelier_id BIGINT UNSIGNED NOT NULL,
    date DATE NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    actor VARCHAR(255) NOT NULL,
    balances JSON NOT NULL,
    difference_count INT UNSIGNED NOT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL,
    INDEX balance_checks_day (atelier_id, date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE daily_shop_reconciliations ADD COLUMN collection_breakdown JSON NULL;

ALTER TABLE purchase_item_returns
    ADD COLUMN cheque_bank_refunded DECIMAL(18,2) NOT NULL DEFAULT 0;

-- Verify the new fields without returning any shop data.
SHOW COLUMNS FROM daily_shop_reconciliations WHERE Field = 'collection_breakdown';
SHOW COLUMNS FROM purchase_item_returns WHERE Field = 'cheque_bank_refunded';
SHOW COLUMNS FROM daily_shop_balance_checks;
