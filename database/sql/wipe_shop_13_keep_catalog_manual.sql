-- پاکسازی دادهٔ عملیاتی فروشگاه ۱۳
-- می‌ماند: کالا، تصویر کالا، دسته‌بندی، پیوند کالا-دسته، تولیدکننده
-- می‌ماند: موجودی فعلی کالا (products.quantity)، ماده اولیه، کالای تولیدی، ماده مصرفی
-- تاریخچهٔ فروش، خرید، فاکتور، تولید و ضایعات پاک می‌شود.
-- موجودی ماده اولیه و مصرفی همان باقیماندهٔ فعلی لات می‌ماند.
-- موجودی کالای تولیدی در یک ردیف اول‌دوره برای هر کالا جمع می‌شود.
--
-- برای ورود و کار فروشگاه این‌ها هم می‌مانند:
-- خود فروشگاه، کاربر ورود، پرسنل، تنظیمات، تعریف حساب صندوق، درخت کدینگ، نگاشت ثبت سند
-- میز و سرویس میز، سطوح اعتبار باشگاه، تنظیم مودیان، مشخصات فروشنده فاکتور رسمی
--
-- پاک می‌شود: فروش، سبد، پیش‌فاکتور، فاکتور خرید، هزینه، درآمد، چک، دسته چک،
-- مشتری و باشگاه، شریک و تسویه و سرمایه، حقوق و وام و حضور، مغایرت روزانه،
-- انتقال و اصلاح مانده حساب، پیش‌پرداخت ذینفع، اسناد و آرتیکل دفتر از جمله بستن سال،
-- مودیان عملیاتی، بازدید روغن، گزارش کمبود موجودی
-- پرداخت اشتراک و سفارش پلن پلتفرم دست نمی‌خورد.
--
-- قبل از اجرا از دیتابیس بکاپ بگیرید.
-- این فایل را خودتان اجرا کنید. اینجا اجرا نمی‌شود.
-- کل فایل را یکجا در تب SQL phpMyAdmin اجرا کنید.
-- اگر phpMyAdmin جداکننده را عوض نکرد، جداکننده را روی $$ بگذارید.
--
-- شناسه فروشگاه: 13
-- اول این را جدا اجرا کنید و نام فروشگاه را ببینید:
-- SELECT id, name FROM ateliers WHERE id = 13;

SET @aid = 13;

-- موجودی فعلی کالای تولیدی قبل از پاک شدن تاریخچه تولید نگه داشته می‌شود.
-- اگر جدول productions نباشد، همین‌جا اجرا می‌ایستد و چیزی پاک نمی‌شود.
DROP TEMPORARY TABLE IF EXISTS wipe_produced_stock;
CREATE TEMPORARY TABLE wipe_produced_stock (
    produced_good_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    remaining_kg DECIMAL(14,6) NOT NULL,
    total_cost DECIMAL(15,2) NOT NULL,
    cost_per_kg DECIMAL(15,2) NOT NULL
);

INSERT INTO wipe_produced_stock (produced_good_id, remaining_kg, total_cost, cost_per_kg)
SELECT
    produced_good_id,
    SUM(remaining_kg),
    ROUND(SUM(remaining_kg * IFNULL(cost_per_kg, 0)), 2),
    ROUND(SUM(remaining_kg * IFNULL(cost_per_kg, 0)) / SUM(remaining_kg), 2)
FROM productions
WHERE atelier_id = @aid
  AND remaining_kg > 0
GROUP BY produced_good_id;

DROP PROCEDURE IF EXISTS `wipe_shop_keep_catalog`;

DELIMITER $$

CREATE PROCEDURE `wipe_shop_keep_catalog`(IN p_aid BIGINT)
SQL SECURITY INVOKER
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLSTATE '42S02' BEGIN END;
    DECLARE CONTINUE HANDLER FOR SQLSTATE '42S22' BEGIN END;

    IF p_aid IS NULL OR p_aid <= 0 OR (SELECT COUNT(*) FROM ateliers WHERE id = p_aid) = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'atelier id is missing';
    END IF;

    SET FOREIGN_KEY_CHECKS = 0;

    -- دفتر
    DELETE l FROM accounting_lines l
    INNER JOIN accounting_vouchers v ON v.id = l.voucher_id
    WHERE v.atelier_id = p_aid;

    DELETE FROM accounting_audit_logs WHERE atelier_id = p_aid;
    DELETE FROM accounting_vouchers WHERE atelier_id = p_aid;

    -- مودیان عملیاتی؛ تنظیم فروشگاه می‌ماند
    DELETE i FROM moadian_document_items i
    INNER JOIN moadian_documents d ON d.id = i.moadian_document_id
    WHERE d.atelier_id = p_aid;

    DELETE FROM moadian_sale_links WHERE atelier_id = p_aid;
    DELETE FROM moadian_documents WHERE atelier_id = p_aid;
    DELETE FROM moadian_api_logs WHERE atelier_id = p_aid;
    DELETE FROM moadian_serial_counters WHERE atelier_id = p_aid;

    -- پیش‌پرداخت ذینفع
    DELETE FROM beneficiary_advance_applications WHERE atelier_id = p_aid;
    DELETE FROM beneficiary_advances WHERE atelier_id = p_aid;

    -- فروش و میز
    DELETE ci FROM cart_items ci
    INNER JOIN carts c ON c.id = ci.cart_id
    WHERE c.atelier_id = p_aid;

    DELETE toi FROM table_order_items toi
    INNER JOIN table_orders t ON t.id = toi.table_order_id
    WHERE t.atelier_id = p_aid;

    DELETE FROM table_service_requests WHERE atelier_id = p_aid;
    DELETE FROM table_pager_calls WHERE atelier_id = p_aid;
    DELETE FROM table_orders WHERE atelier_id = p_aid;
    DELETE FROM proforma_invoices WHERE atelier_id = p_aid;

    DELETE psc FROM purchase_stock_consumptions psc
    INNER JOIN purchased_products pp ON pp.id = psc.purchased_product_id
    INNER JOIN purchases p ON p.id = pp.purchase_id
    WHERE p.atelier_id = p_aid;

    DELETE ip FROM installment_payments ip
    INNER JOIN purchases p ON p.id = ip.purchase_id
    WHERE p.atelier_id = p_aid;

    DELETE inst FROM installments inst
    INNER JOIN purchases p ON p.id = inst.purchase_id
    WHERE p.atelier_id = p_aid;

    DELETE pdp FROM purchase_debt_payments pdp
    INNER JOIN purchases p ON p.id = pdp.purchase_id
    WHERE p.atelier_id = p_aid;

    DELETE pp FROM purchased_products pp
    INNER JOIN purchases p ON p.id = pp.purchase_id
    WHERE p.atelier_id = p_aid;

    DELETE FROM purchase_item_returns WHERE atelier_id = p_aid;
    DELETE FROM returned_products WHERE atelier_id = p_aid;
    DELETE FROM user_credit_grants WHERE atelier_id = p_aid;
    DELETE FROM shop_sms_logs WHERE atelier_id = p_aid;
    DELETE FROM shop_daily_ticket_counters WHERE atelier_id = p_aid;
    DELETE FROM purchases WHERE atelier_id = p_aid;
    DELETE FROM carts WHERE atelier_id = p_aid;

    -- روغن: بازدید پاک، تعریف کالا می‌ماند
    DELETE i FROM oil_visit_items i
    INNER JOIN oil_visits v ON v.id = i.oil_visit_id
    WHERE v.atelier_id = p_aid;

    DELETE FROM oil_reminder_sms WHERE atelier_id = p_aid;
    DELETE FROM oil_visits WHERE atelier_id = p_aid;

    -- حقوق، وام، حضور
    DELETE FROM employee_payroll_items WHERE atelier_id = p_aid;
    DELETE FROM employee_payroll_payments WHERE atelier_id = p_aid;
    DELETE FROM employee_payrolls WHERE atelier_id = p_aid;
    DELETE FROM employee_loans WHERE atelier_id = p_aid;
    DELETE FROM employee_attendance_days WHERE atelier_id = p_aid;

    -- شرکا
    DELETE l FROM shop_partner_settlement_lines l
    INNER JOIN shop_partner_settlements s ON s.id = l.settlement_id
    WHERE s.atelier_id = p_aid;

    DELETE FROM shop_partner_capital_movements WHERE atelier_id = p_aid;
    DELETE FROM shop_partner_settlements WHERE atelier_id = p_aid;
    DELETE FROM shop_partner_activity_logs WHERE atelier_id = p_aid;
    DELETE FROM shop_partners WHERE atelier_id = p_aid;

    -- صندوق و مغایرت
    DELETE d FROM daily_shop_reconciliation_account_deposits d
    INNER JOIN daily_shop_reconciliations r ON r.id = d.reconciliation_id
    WHERE r.atelier_id = p_aid;

    DELETE FROM daily_shop_reconciliations WHERE atelier_id = p_aid;
    DELETE FROM daily_shop_reconciliation_deposits WHERE atelier_id = p_aid;
    DELETE FROM shop_account_transfers WHERE atelier_id = p_aid;
    DELETE FROM shop_account_balance_adjustments WHERE atelier_id = p_aid;
    DELETE FROM manual_trades WHERE atelier_id = p_aid;

    -- پرداخت اسناد، چک، فاکتور، هزینه، درآمد
    DELETE FROM document_payments WHERE atelier_id = p_aid;

    DELETE lv FROM cheque_book_leaves lv
    INNER JOIN cheque_books b ON b.id = lv.cheque_book_id
    WHERE b.atelier_id = p_aid;

    DELETE FROM cheque_books WHERE atelier_id = p_aid;
    DELETE FROM cheques WHERE atelier_id = p_aid;

    UPDATE raw_material_lots
    SET invoice_id = NULL, invoice_item_id = NULL
    WHERE atelier_id = p_aid;

    UPDATE consumable_material_lots
    SET invoice_id = NULL, invoice_item_id = NULL
    WHERE atelier_id = p_aid;

    DELETE ii FROM invoice_items ii
    INNER JOIN invoices i ON i.id = ii.invoice_id
    WHERE i.atelier_id = p_aid;

    DELETE FROM invoices WHERE atelier_id = p_aid;
    DELETE FROM expenses WHERE atelier_id = p_aid;
    DELETE FROM incomes WHERE atelier_id = p_aid;
    DELETE FROM formal_invoice_buyer_profiles WHERE atelier_id = p_aid;

    -- موجودی مصرفی: تاریخچه برداشت پاک، باقیمانده می‌ماند
    DELETE s FROM consumable_withdrawal_slices s
    INNER JOIN consumable_withdrawals w ON w.id = s.consumable_withdrawal_id
    WHERE w.atelier_id = p_aid;

    DELETE FROM consumable_withdrawals WHERE atelier_id = p_aid;

    DELETE FROM consumable_material_lots
    WHERE atelier_id = p_aid
      AND remaining <= 0;

    UPDATE consumable_material_lots
    SET quantity = remaining,
        note = 'موجودی اول دوره پس از پاکسازی'
    WHERE atelier_id = p_aid
      AND remaining > 0;

    -- موجودی ماده اولیه: باقیمانده فعلی می‌ماند
    DELETE FROM raw_material_lots
    WHERE atelier_id = p_aid
      AND remaining_kg <= 0;

    UPDATE raw_material_lots
    SET quantity_kg = remaining_kg,
        note = 'موجودی اول دوره پس از پاکسازی'
    WHERE atelier_id = p_aid
      AND remaining_kg > 0;

    -- تولید: تاریخچه پاک، موجودی فعلی در یک ردیف اول‌دوره
    DELETE c FROM inventory_waste_consumptions c
    INNER JOIN inventory_wastes w ON w.id = c.inventory_waste_id
    WHERE w.atelier_id = p_aid;

    DELETE FROM inventory_wastes WHERE atelier_id = p_aid;

    DELETE pc FROM production_consumptions pc
    INNER JOIN productions pr ON pr.id = pc.production_id
    WHERE pr.atelier_id = p_aid;

    DELETE FROM productions WHERE atelier_id = p_aid;

    INSERT INTO productions (
        atelier_id, produced_good_id, quantity_kg, remaining_kg,
        total_cost, cost_per_kg, note, created_at, updated_at
    )
    SELECT
        p_aid,
        produced_good_id,
        remaining_kg,
        remaining_kg,
        total_cost,
        cost_per_kg,
        'موجودی اول دوره پس از پاکسازی',
        NOW(),
        NOW()
    FROM wipe_produced_stock
    WHERE remaining_kg > 0;

    DELETE FROM low_stock_reports WHERE atelier_id = p_aid;
    DELETE FROM product_stock_notify_requests WHERE atelier_id = p_aid;
    DELETE FROM category_stock_notify_requests WHERE atelier_id = p_aid;

    -- مشتری و باشگاه
    DELETE m FROM shop_customer_group_members m
    INNER JOIN shop_customer_groups g ON g.id = m.group_id
    WHERE g.atelier_id = p_aid;

    DELETE FROM shop_customer_groups WHERE atelier_id = p_aid;
    DELETE FROM shop_customer_metrics WHERE atelier_id = p_aid;
    DELETE FROM shop_segment_thresholds WHERE atelier_id = p_aid;
    DELETE FROM shop_customer_segments WHERE atelier_id = p_aid;
    DELETE FROM shop_smart_actions WHERE atelier_id = p_aid;

    DELETE l FROM shop_campaign_logs l
    INNER JOIN shop_campaigns c ON c.id = l.campaign_id
    WHERE c.atelier_id = p_aid;

    DELETE r FROM shop_campaign_runs r
    INNER JOIN shop_campaigns c ON c.id = r.campaign_id
    WHERE c.atelier_id = p_aid;

    DELETE a FROM shop_campaign_actions a
    INNER JOIN shop_campaigns c ON c.id = a.campaign_id
    WHERE c.atelier_id = p_aid;

    DELETE r FROM shop_campaign_rules r
    INNER JOIN shop_campaigns c ON c.id = r.campaign_id
    WHERE c.atelier_id = p_aid;

    DELETE FROM shop_campaigns WHERE atelier_id = p_aid;

    DELETE a FROM customer_addresses a
    INNER JOIN customers c ON c.id = a.customer_id
    WHERE c.atelier_id = p_aid;

    DELETE FROM customers WHERE atelier_id = p_aid;
    DELETE FROM user_shiksho WHERE atelier_id = p_aid;
    DELETE FROM confirmation_codes WHERE atelier_id = p_aid;

    SET FOREIGN_KEY_CHECKS = 1;
END$$

DELIMITER ;

CALL `wipe_shop_keep_catalog`(@aid);
DROP PROCEDURE IF EXISTS `wipe_shop_keep_catalog`;
DROP TEMPORARY TABLE IF EXISTS wipe_produced_stock;

-- کنترل بعد از اجرا
SELECT
    (SELECT name FROM ateliers WHERE id = @aid) AS shop_name,
    (SELECT COUNT(*) FROM products WHERE atelier_id = @aid) AS products_kept,
    (SELECT IFNULL(SUM(quantity), 0) FROM products WHERE atelier_id = @aid) AS product_qty_kept,
    (SELECT COUNT(*) FROM categories WHERE atelier_id = @aid) AS categories_kept,
    (SELECT COUNT(*) FROM raw_materials WHERE atelier_id = @aid) AS raw_materials_kept,
    (SELECT IFNULL(SUM(remaining_kg), 0) FROM raw_material_lots WHERE atelier_id = @aid) AS raw_stock_kept,
    (SELECT COUNT(*) FROM produced_goods WHERE atelier_id = @aid) AS produced_goods_kept,
    (SELECT IFNULL(SUM(remaining_kg), 0) FROM productions WHERE atelier_id = @aid) AS produced_stock_kept,
    (SELECT COUNT(*) FROM consumable_materials WHERE atelier_id = @aid) AS consumables_kept,
    (SELECT IFNULL(SUM(remaining), 0) FROM consumable_material_lots WHERE atelier_id = @aid) AS consumable_stock_kept,
    (SELECT COUNT(*) FROM purchases WHERE atelier_id = @aid) AS purchases_left,
    (SELECT COUNT(*) FROM invoices WHERE atelier_id = @aid) AS invoices_left,
    (SELECT COUNT(*) FROM expenses WHERE atelier_id = @aid) AS expenses_left,
    (SELECT COUNT(*) FROM incomes WHERE atelier_id = @aid) AS incomes_left,
    (SELECT COUNT(*) FROM cheques WHERE atelier_id = @aid) AS cheques_left,
    (SELECT COUNT(*) FROM customers WHERE atelier_id = @aid) AS customers_left,
    (SELECT COUNT(*) FROM accounting_vouchers WHERE atelier_id = @aid) AS vouchers_left,
    (SELECT COUNT(*) FROM shop_partners WHERE atelier_id = @aid) AS partners_left;
