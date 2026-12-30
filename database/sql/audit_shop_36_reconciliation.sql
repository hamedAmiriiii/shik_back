-- Read only. Store 36, default chart. A difference is a review item, not an instruction to repost.
SELECT v.id, v.date, v.source_type, v.source_id, v.status, v.reverses_voucher_id,
       a.code, l.debit, l.credit, l.debit - l.credit AS movement
FROM shikdbqxy_db.accounting_vouchers v
JOIN shikdbqxy_db.accounting_lines l ON l.voucher_id = v.id
JOIN shikdbqxy_db.accounting_accounts a ON a.id = l.account_id AND a.atelier_id = v.atelier_id
WHERE v.atelier_id = 36 AND a.code IN ('11101','11102','11111')
  AND v.status IN ('posted','reversed')
ORDER BY v.date, v.id, l.id;

-- Flag vouchers out of balance (including empty vouchers).
SELECT v.id, v.source_type, v.source_id, SUM(l.debit) AS debit, SUM(l.credit) AS credit
FROM shikdbqxy_db.accounting_vouchers v
LEFT JOIN shikdbqxy_db.accounting_lines l ON l.voucher_id = v.id
WHERE v.atelier_id = 36 AND v.status IN ('posted','reversed')
GROUP BY v.id, v.source_type, v.source_id
HAVING COUNT(l.id) = 0 OR SUM(l.debit) <> SUM(l.credit);

-- Compare gross returns to the debit posted to sales returns. Review VAT and discounts separately.
SELECT r.id, r.purchase_id, r.created_at, r.return_sale_total, r.credit_used_refund,
       r.cash_refunded, r.card_refunded, r.card_refund_destination,
       COALESCE(SUM(CASE WHEN a.code = '412' THEN l.debit - l.credit ELSE 0 END), 0) AS return_debit
FROM shikdbqxy_db.purchase_item_returns r
LEFT JOIN shikdbqxy_db.accounting_vouchers v ON v.atelier_id = r.atelier_id
 AND v.source_type = 'purchase_return' AND v.source_id = r.id AND v.status IN ('posted','reversed')
LEFT JOIN shikdbqxy_db.accounting_lines l ON l.voucher_id = v.id
LEFT JOIN shikdbqxy_db.accounting_accounts a ON a.id = l.account_id AND a.atelier_id = r.atelier_id
WHERE r.atelier_id = 36
GROUP BY r.id, r.purchase_id, r.created_at, r.return_sale_total, r.credit_used_refund,
         r.cash_refunded, r.card_refunded, r.card_refund_destination
ORDER BY r.id;
