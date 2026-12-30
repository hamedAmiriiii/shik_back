-- Alternative to migration 2026_12_30_000002. Run once before rollout.
ALTER TABLE purchase_item_returns
    ADD COLUMN cheque_bank_refunded DECIMAL(18,2) NOT NULL DEFAULT 0;
