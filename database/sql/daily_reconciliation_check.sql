-- Read-only preflight. Run with the application database selected.
SELECT DATABASE() AS selected_database;
SHOW COLUMNS FROM daily_shop_reconciliations WHERE Field = 'collection_breakdown';
SHOW COLUMNS FROM purchase_item_returns WHERE Field = 'cheque_bank_refunded';
SHOW TABLES LIKE 'daily\_shop\_balance\_checks';
