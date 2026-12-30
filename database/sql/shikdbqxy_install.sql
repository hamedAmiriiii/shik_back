-- One-time manual install for shikdbqxy_db only. Back up first. Stop on any error and recheck before retrying.
SET SESSION lock_wait_timeout = 5;
CREATE TABLE shikdbqxy_db.daily_shop_balance_checks (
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

ALTER TABLE shikdbqxy_db.daily_shop_reconciliations ADD COLUMN collection_breakdown JSON NULL, ALGORITHM=INSTANT;

ALTER TABLE shikdbqxy_db.purchase_item_returns
    ADD COLUMN cheque_bank_refunded DECIMAL(18,2) NOT NULL DEFAULT 0, ALGORITHM=INSTANT;

-- Verify the new fields without returning any shop data.
SHOW COLUMNS FROM shikdbqxy_db.daily_shop_reconciliations WHERE Field = 'collection_breakdown';
SHOW COLUMNS FROM shikdbqxy_db.purchase_item_returns WHERE Field = 'cheque_bank_refunded';
SHOW COLUMNS FROM shikdbqxy_db.daily_shop_balance_checks;

