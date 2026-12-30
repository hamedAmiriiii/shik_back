-- Alternative to migration 2026_12_30_000003. No changes to existing vouchers.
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
