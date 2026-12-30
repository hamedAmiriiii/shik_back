-- Alternative to migration 2026_12_30_000001. Run once before deployment.
ALTER TABLE daily_shop_reconciliations ADD COLUMN collection_breakdown JSON NULL;
