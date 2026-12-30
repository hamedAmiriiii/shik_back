-- Recovery for manual install ONLY. Running this file as-is only inspects the schema.
-- First pause writes and workers, back up current data and roll back the application.
-- Prefer leaving all additive schema in place. If necessary, manually run ONLY the
-- commented RENAME statements matching objects created by this release.
-- Check for existing archive names before each rename. Never overwrite an archive.
-- This does not undo new vouchers or any business transactions.
SHOW TABLES FROM shikdbqxy_db LIKE 'daily_shop_balance_checks%';
SHOW COLUMNS FROM shikdbqxy_db.purchase_item_returns LIKE 'cheque_bank_refunded%';
SHOW COLUMNS FROM shikdbqxy_db.daily_shop_reconciliations LIKE 'collection_breakdown%';

-- SET SESSION lock_wait_timeout = 5;
-- RENAME TABLE shikdbqxy_db.daily_shop_balance_checks TO shikdbqxy_db.daily_shop_balance_checks_archive_20261230;
-- ALTER TABLE shikdbqxy_db.purchase_item_returns RENAME COLUMN cheque_bank_refunded TO cheque_bank_refunded_archive_20261230;
-- ALTER TABLE shikdbqxy_db.daily_shop_reconciliations RENAME COLUMN collection_breakdown TO collection_breakdown_archive_20261230;

-- Restore original names before redeploying. Do not run setup on top of archives.
