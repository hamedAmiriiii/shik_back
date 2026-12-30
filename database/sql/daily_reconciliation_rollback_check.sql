-- Read only. First run the three SHOW statements. Save the results before installation.
SELECT DATABASE() AS selected_database, VERSION() AS server_version;
SHOW COLUMNS FROM shikdbqxy_db.daily_shop_reconciliations WHERE Field = 'collection_breakdown';
SHOW COLUMNS FROM shikdbqxy_db.purchase_item_returns WHERE Field = 'cheque_bank_refunded';
SHOW TABLES FROM shikdbqxy_db LIKE 'daily\_shop\_balance\_checks';

-- After installation, select and run only the individual counts for objects confirmed above.
-- Counts cover every store. Zero is not evidence that an object was created by this release.
-- SELECT COUNT(*) AS saved_breakdowns FROM shikdbqxy_db.daily_shop_reconciliations WHERE collection_breakdown IS NOT NULL;
-- SELECT COUNT(*) AS cheque_payments FROM shikdbqxy_db.purchase_item_returns WHERE cheque_bank_refunded <> 0;
-- SELECT COUNT(*) AS balance_checks FROM shikdbqxy_db.daily_shop_balance_checks;
