<?php

namespace App\Services;

/**
 * فهرست جداول پشتیبان فروشگاه.
 * ترتیب: والد قبل از فرزند (درج). حذف برعکس همین فهرست است.
 */
class ShopBackupTables
{
    public const FORMAT = 'atelier-shop-backup';

    public const VERSION = 4;

    /**
     * تنظیماتی که متعلق به پلتفرم است و با بازگردانی عوض نمی‌شود.
     */
    public const PRESERVED_SETTING_KEYS = [
        'shop_sms_quota',
        'google_oauth_refresh_token',
        'google_oauth_email',
        'google_sheet_spreadsheet_id',
    ];

    /** هرگز وارد فایل پشتیبان یا گوگل شیت نمی‌شوند */
    public const EXCLUDED_SETTING_KEYS = [
        'google_oauth_refresh_token',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'shop_accounts',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'accounting_accounts',
                'scope' => 'atelier',
                'fks' => [
                    'parent_id' => 'accounting_accounts',
                ],
                'typed_fks' => [
                    'linked_id' => [
                        'column' => 'linked_type',
                        'map' => [
                            \App\Models\AccountingAccount::LINK_SHOP_ACCOUNT => 'shop_accounts',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'accounting_posting_maps',
                'scope' => 'atelier',
                'fks' => [
                    'account_id' => 'accounting_accounts',
                ],
            ],
            [
                'name' => 'settings',
                'scope' => 'atelier',
                'fks' => [],
                'preserve_keys' => self::PRESERVED_SETTING_KEYS,
                'exclude_keys' => self::EXCLUDED_SETTING_KEYS,
            ],
            [
                'name' => 'formal_invoice_seller_profiles',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'formal_invoice_buyer_profiles',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_loyalty_credit_tiers',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'moadian_shop_settings',
                'scope' => 'atelier',
                'fks' => [
                    'start_purchase_id' => 'purchases',
                ],
            ],
            [
                'name' => 'moadian_stuff_ids',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'moadian_serial_counters',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'manufacturers',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'categories',
                'scope' => 'atelier',
                'fks' => [
                    'parent_id' => 'categories',
                ],
                'files' => ['image'],
            ],
            [
                'name' => 'products',
                'scope' => 'atelier',
                'fks' => [
                    'manufacturer_id' => 'manufacturers',
                ],
            ],
            [
                'name' => 'product_images',
                'scope' => 'parent',
                'parent' => 'products',
                'parent_key' => 'product_id',
                'fks' => [
                    'product_id' => 'products',
                ],
                'files' => ['image_path'],
            ],
            [
                'name' => 'category_product',
                'scope' => 'parent',
                'parent' => 'products',
                'parent_key' => 'product_id',
                'fks' => [
                    'category_id' => 'categories',
                    'product_id' => 'products',
                ],
            ],
            [
                'name' => 'raw_materials',
                'scope' => 'atelier',
                'fks' => [],
                'files' => ['layer_image_path'],
            ],
            [
                'name' => 'consumable_materials',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'low_stock_reports',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'produced_goods',
                'scope' => 'atelier',
                'fks' => [],
                'files' => ['cover_image_path'],
            ],
            [
                'name' => 'category_produced_good',
                'scope' => 'parent',
                'parent' => 'produced_goods',
                'parent_key' => 'produced_good_id',
                'fks' => [
                    'category_id' => 'categories',
                    'produced_good_id' => 'produced_goods',
                ],
            ],
            [
                'name' => 'produced_good_ingredients',
                'scope' => 'parent',
                'parent' => 'produced_goods',
                'parent_key' => 'produced_good_id',
                'fks' => [
                    'produced_good_id' => 'produced_goods',
                    'raw_material_id' => 'raw_materials',
                    'ingredient_produced_good_id' => 'produced_goods',
                    'consumable_material_id' => 'consumable_materials',
                ],
            ],
            [
                'name' => 'oil_products',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_employees',
                'scope' => 'atelier',
                'fks' => [],
                'skip_columns' => ['user_id'],
            ],
            [
                'name' => 'employee_payroll_item_templates',
                'scope' => 'atelier',
                'fks' => [
                    'shop_employee_id' => 'shop_employees',
                ],
            ],
            [
                'name' => 'employee_loans',
                'scope' => 'atelier',
                'fks' => [
                    'shop_employee_id' => 'shop_employees',
                ],
            ],
            [
                'name' => 'employee_attendance_days',
                'scope' => 'atelier',
                'fks' => [
                    'shop_employee_id' => 'shop_employees',
                ],
            ],
            [
                'name' => 'shop_tables',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_services',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'table_service_requests',
                'scope' => 'atelier',
                'fks' => [
                    'shop_table_id' => 'shop_tables',
                    'shop_service_id' => 'shop_services',
                ],
            ],
            [
                'name' => 'table_pager_calls',
                'scope' => 'atelier',
                'fks' => [
                    'shop_table_id' => 'shop_tables',
                ],
            ],
            [
                'name' => 'customers',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'customer_addresses',
                'scope' => 'parent',
                'parent' => 'customers',
                'parent_key' => 'customer_id',
                'fks' => [
                    'customer_id' => 'customers',
                ],
            ],
            [
                'name' => 'user_shiksho',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_customer_groups',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_customer_group_members',
                'scope' => 'parent',
                'parent' => 'shop_customer_groups',
                'parent_key' => 'group_id',
                'fks' => [
                    'group_id' => 'shop_customer_groups',
                ],
            ],
            [
                'name' => 'product_stock_notify_requests',
                'scope' => 'atelier',
                'fks' => [
                    'product_id' => 'products',
                ],
            ],
            [
                'name' => 'category_stock_notify_requests',
                'scope' => 'atelier',
                'fks' => [
                    'category_id' => 'categories',
                ],
            ],
            [
                'name' => 'shop_customer_metrics',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_segment_thresholds',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_customer_segments',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_smart_actions',
                'scope' => 'atelier',
                'fks' => [
                    'campaign_id' => 'shop_campaigns',
                ],
            ],
            [
                'name' => 'shop_campaigns',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_campaign_rules',
                'scope' => 'parent',
                'parent' => 'shop_campaigns',
                'parent_key' => 'campaign_id',
                'fks' => [
                    'campaign_id' => 'shop_campaigns',
                ],
            ],
            [
                'name' => 'shop_campaign_actions',
                'scope' => 'parent',
                'parent' => 'shop_campaigns',
                'parent_key' => 'campaign_id',
                'fks' => [
                    'campaign_id' => 'shop_campaigns',
                ],
            ],
            [
                'name' => 'shop_campaign_runs',
                'scope' => 'parent',
                'parent' => 'shop_campaigns',
                'parent_key' => 'campaign_id',
                'fks' => [
                    'campaign_id' => 'shop_campaigns',
                ],
            ],
            [
                'name' => 'shop_campaign_logs',
                'scope' => 'parent',
                'parent' => 'shop_campaigns',
                'parent_key' => 'campaign_id',
                'fks' => [
                    'campaign_id' => 'shop_campaigns',
                    'run_id' => 'shop_campaign_runs',
                ],
            ],
            [
                'name' => 'cheque_books',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'cheque_book_leaves',
                'scope' => 'parent',
                'parent' => 'cheque_books',
                'parent_key' => 'cheque_book_id',
                'fks' => [
                    'cheque_book_id' => 'cheque_books',
                    'cheque_id' => 'cheques',
                ],
            ],
            [
                'name' => 'proforma_invoices',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'carts',
                'scope' => 'atelier',
                'fks' => [
                    'customer_id' => 'customers',
                    'address_id' => 'customer_addresses',
                ],
            ],
            [
                'name' => 'cart_items',
                'scope' => 'parent',
                'parent' => 'carts',
                'parent_key' => 'cart_id',
                'fks' => [
                    'cart_id' => 'carts',
                    'product_id' => 'products',
                ],
            ],
            [
                'name' => 'invoices',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                    'cheque_id' => 'cheques',
                    'beneficiary_id' => 'user_shiksho',
                ],
                'files' => ['image_path'],
            ],
            [
                'name' => 'invoice_items',
                'scope' => 'parent',
                'parent' => 'invoices',
                'parent_key' => 'invoice_id',
                'fks' => [
                    'invoice_id' => 'invoices',
                ],
            ],
            [
                'name' => 'expenses',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                    'cheque_id' => 'cheques',
                    'beneficiary_id' => 'user_shiksho',
                    'accounting_account_id' => 'accounting_accounts',
                ],
                'files' => ['image_path'],
                'typed_fks' => [
                    'credit_source_id' => [
                        'column' => 'credit_source',
                        'map' => [
                            'loyalty_purchase' => 'purchases',
                            'purchase_return' => 'purchase_item_returns',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'expense_items',
                'scope' => 'parent',
                'parent' => 'expenses',
                'parent_key' => 'expense_id',
                'fks' => [
                    'expense_id' => 'expenses',
                    'accounting_account_id' => 'accounting_accounts',
                ],
            ],
            [
                'name' => 'shop_partners',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'shop_partner_settlements',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'shop_partner_settlement_lines',
                'scope' => 'parent',
                'parent' => 'shop_partner_settlements',
                'parent_key' => 'settlement_id',
                'fks' => [
                    'settlement_id' => 'shop_partner_settlements',
                    'partner_id' => 'shop_partners',
                ],
            ],
            [
                'name' => 'shop_partner_capital_movements',
                'scope' => 'atelier',
                'fks' => [
                    'partner_id' => 'shop_partners',
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'shop_partner_activity_logs',
                'scope' => 'atelier',
                'fks' => [
                    'partner_id' => 'shop_partners',
                    'settlement_id' => 'shop_partner_settlements',
                ],
                'skip_columns' => ['user_id'],
            ],
            [
                'name' => 'incomes',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'cheques',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                    'purchase_id' => 'purchases',
                    'invoice_id' => 'invoices',
                    'expense_id' => 'expenses',
                    'income_id' => 'incomes',
                    'cheque_book_leaf_id' => 'cheque_book_leaves',
                    'transferred_to_beneficiary_id' => 'user_shiksho',
                    'transferred_to_invoice_id' => 'invoices',
                    'transferred_to_expense_id' => 'expenses',
                    'transfer_document_payment_id' => 'document_payments',
                ],
            ],
            [
                'name' => 'document_payments',
                'scope' => 'atelier',
                'fks' => [
                    'invoice_id' => 'invoices',
                    'expense_id' => 'expenses',
                    'shop_account_id' => 'shop_accounts',
                    'cheque_id' => 'cheques',
                ],
            ],
            [
                'name' => 'raw_material_lots',
                'scope' => 'atelier',
                'fks' => [
                    'raw_material_id' => 'raw_materials',
                    'invoice_id' => 'invoices',
                    'invoice_item_id' => 'invoice_items',
                ],
            ],
            [
                'name' => 'consumable_material_lots',
                'scope' => 'atelier',
                'fks' => [
                    'consumable_material_id' => 'consumable_materials',
                    'invoice_id' => 'invoices',
                    'invoice_item_id' => 'invoice_items',
                ],
            ],
            [
                'name' => 'productions',
                'scope' => 'atelier',
                'fks' => [
                    'produced_good_id' => 'produced_goods',
                ],
            ],
            [
                'name' => 'production_consumptions',
                'scope' => 'parent',
                'parent' => 'productions',
                'parent_key' => 'production_id',
                'fks' => [
                    'production_id' => 'productions',
                    'raw_material_id' => 'raw_materials',
                    'raw_material_lot_id' => 'raw_material_lots',
                    'ingredient_produced_good_id' => 'produced_goods',
                    'source_production_id' => 'productions',
                ],
            ],
            [
                'name' => 'inventory_wastes',
                'scope' => 'atelier',
                'fks' => [
                    'raw_material_id' => 'raw_materials',
                    'produced_good_id' => 'produced_goods',
                ],
            ],
            [
                'name' => 'inventory_waste_consumptions',
                'scope' => 'parent',
                'parent' => 'inventory_wastes',
                'parent_key' => 'inventory_waste_id',
                'fks' => [
                    'inventory_waste_id' => 'inventory_wastes',
                    'raw_material_lot_id' => 'raw_material_lots',
                    'production_id' => 'productions',
                ],
            ],
            [
                'name' => 'consumable_withdrawals',
                'scope' => 'atelier',
                'fks' => [
                    'consumable_material_id' => 'consumable_materials',
                    'production_id' => 'productions',
                ],
            ],
            [
                'name' => 'consumable_withdrawal_slices',
                'scope' => 'parent',
                'parent' => 'consumable_withdrawals',
                'parent_key' => 'consumable_withdrawal_id',
                'fks' => [
                    'consumable_withdrawal_id' => 'consumable_withdrawals',
                    'consumable_material_lot_id' => 'consumable_material_lots',
                ],
            ],
            [
                'name' => 'oil_visits',
                'scope' => 'atelier',
                'fks' => [],
                'skip_columns' => ['created_by'],
            ],
            [
                'name' => 'oil_visit_items',
                'scope' => 'parent',
                'parent' => 'oil_visits',
                'parent_key' => 'oil_visit_id',
                'fks' => [
                    'oil_visit_id' => 'oil_visits',
                    'oil_product_id' => 'oil_products',
                ],
            ],
            [
                'name' => 'oil_reminder_sms',
                'scope' => 'atelier',
                'fks' => [
                    'oil_visit_id' => 'oil_visits',
                ],
            ],
            [
                'name' => 'purchases',
                'scope' => 'atelier',
                'fks' => [
                    'cart_id' => 'carts',
                    'cheque_id' => 'cheques',
                    'shop_table_id' => 'shop_tables',
                    'oil_visit_id' => 'oil_visits',
                ],
            ],
            [
                'name' => 'purchased_products',
                'scope' => 'parent',
                'parent' => 'purchases',
                'parent_key' => 'purchase_id',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'product_id' => 'products',
                    'produced_good_id' => 'produced_goods',
                    'raw_material_id' => 'raw_materials',
                ],
            ],
            [
                'name' => 'moadian_documents',
                'scope' => 'atelier',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'reference_document_id' => 'moadian_documents',
                ],
                'skip_columns' => ['user_id'],
            ],
            [
                'name' => 'moadian_document_items',
                'scope' => 'parent',
                'parent' => 'moadian_documents',
                'parent_key' => 'moadian_document_id',
                'fks' => [
                    'moadian_document_id' => 'moadian_documents',
                    'purchased_product_id' => 'purchased_products',
                ],
            ],
            [
                'name' => 'moadian_sale_links',
                'scope' => 'atelier',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'head_document_id' => 'moadian_documents',
                ],
            ],
            [
                'name' => 'shop_daily_ticket_counters',
                'scope' => 'atelier',
                'fks' => [],
            ],
            [
                'name' => 'purchase_stock_consumptions',
                'scope' => 'parent',
                'parent' => 'purchased_products',
                'parent_key' => 'purchased_product_id',
                'fks' => [
                    'purchased_product_id' => 'purchased_products',
                    'production_id' => 'productions',
                    'raw_material_lot_id' => 'raw_material_lots',
                ],
            ],
            [
                'name' => 'installments',
                'scope' => 'parent',
                'parent' => 'purchases',
                'parent_key' => 'purchase_id',
                'fks' => [
                    'purchase_id' => 'purchases',
                ],
            ],
            [
                'name' => 'installment_payments',
                'scope' => 'parent',
                'parent' => 'purchases',
                'parent_key' => 'purchase_id',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'installment_id' => 'installments',
                ],
            ],
            [
                'name' => 'purchase_debt_payments',
                'scope' => 'parent',
                'parent' => 'purchases',
                'parent_key' => 'purchase_id',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'shop_account_id' => 'shop_accounts',
                    'cheque_id' => 'cheques',
                ],
            ],
            [
                'name' => 'user_credit_grants',
                'scope' => 'atelier',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'campaign_id' => 'shop_campaigns',
                ],
            ],
            [
                'name' => 'purchase_item_returns',
                'scope' => 'atelier',
                'fks' => [
                    'purchase_id' => 'purchases',
                    'purchased_product_id' => 'purchased_products',
                    'product_id' => 'products',
                    'produced_good_id' => 'produced_goods',
                    'raw_material_id' => 'raw_materials',
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'returned_products',
                'scope' => 'atelier',
                'fks' => [
                    'product_id' => 'products',
                    'purchase_id' => 'purchases',
                ],
            ],
            [
                'name' => 'table_orders',
                'scope' => 'atelier',
                'fks' => [
                    'shop_table_id' => 'shop_tables',
                    'purchase_id' => 'purchases',
                ],
                'files' => ['receipt_path'],
            ],
            [
                'name' => 'table_order_items',
                'scope' => 'parent',
                'parent' => 'table_orders',
                'parent_key' => 'table_order_id',
                'fks' => [
                    'table_order_id' => 'table_orders',
                    'product_id' => 'products',
                    'produced_good_id' => 'produced_goods',
                    'raw_material_id' => 'raw_materials',
                ],
            ],
            [
                'name' => 'employee_payrolls',
                'scope' => 'atelier',
                'fks' => [
                    'shop_employee_id' => 'shop_employees',
                    'expense_id' => 'expenses',
                ],
                'skip_columns' => ['paid_by_user_id'],
            ],
            [
                'name' => 'employee_payroll_items',
                'scope' => 'atelier',
                'fks' => [
                    'payroll_id' => 'employee_payrolls',
                ],
            ],
            [
                'name' => 'employee_payroll_payments',
                'scope' => 'atelier',
                'fks' => [
                    'payroll_id' => 'employee_payrolls',
                    'expense_id' => 'expenses',
                ],
                'skip_columns' => ['paid_by_user_id'],
            ],
            [
                'name' => 'daily_shop_reconciliation_deposits',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'daily_shop_balance_checks',
                'scope' => 'atelier',
            ],
            [
                'name' => 'daily_shop_reconciliations',
                'scope' => 'atelier',
                'fks' => [
                    'deposit_record_account_1_id' => 'daily_shop_reconciliation_deposits',
                    'deposit_record_account_2_id' => 'daily_shop_reconciliation_deposits',
                    'deposit_record_cash_id' => 'daily_shop_reconciliation_deposits',
                ],
            ],
            [
                'name' => 'daily_shop_reconciliation_account_deposits',
                'scope' => 'parent',
                'parent' => 'daily_shop_reconciliations',
                'parent_key' => 'reconciliation_id',
                'fks' => [
                    'reconciliation_id' => 'daily_shop_reconciliations',
                    'shop_account_id' => 'shop_accounts',
                    'deposit_record_id' => 'daily_shop_reconciliation_deposits',
                ],
            ],
            [
                'name' => 'shop_account_transfers',
                'scope' => 'atelier',
                'fks' => [
                    'from_shop_account_id' => 'shop_accounts',
                    'to_shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'shop_account_balance_adjustments',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'manual_trades',
                'scope' => 'atelier',
                'fks' => [
                    'shop_account_id' => 'shop_accounts',
                ],
            ],
            [
                'name' => 'shop_sms_logs',
                'scope' => 'atelier',
                'fks' => [
                    'purchase_id' => 'purchases',
                ],
            ],
            [
                'name' => 'accounting_vouchers',
                'scope' => 'atelier',
                'fks' => [
                    'reverses_voucher_id' => 'accounting_vouchers',
                ],
                'polymorphic_fks' => [
                    'source_id' => [
                        'column' => 'source_type',
                        'map' => self::voucherSourceTables(),
                    ],
                ],
                'skip_columns' => ['created_by'],
                'rewrite_active_source_key' => true,
            ],
            [
                'name' => 'beneficiary_advances',
                'scope' => 'atelier',
                'fks' => [
                    'beneficiary_id' => 'user_shiksho',
                    'cheque_id' => 'cheques',
                    'settled_invoice_id' => 'invoices',
                    'settled_expense_id' => 'expenses',
                ],
            ],
            [
                'name' => 'beneficiary_advance_applications',
                'scope' => 'atelier',
                'fks' => [
                    'advance_id' => 'beneficiary_advances',
                    'invoice_id' => 'invoices',
                    'expense_id' => 'expenses',
                    'document_payment_id' => 'document_payments',
                ],
            ],
            [
                'name' => 'accounting_audit_logs',
                'scope' => 'atelier',
                'fks' => [
                    'voucher_id' => 'accounting_vouchers',
                    'related_voucher_id' => 'accounting_vouchers',
                ],
                'skip_columns' => ['user_id'],
            ],
            [
                'name' => 'accounting_lines',
                'scope' => 'parent',
                'parent' => 'accounting_vouchers',
                'parent_key' => 'voucher_id',
                'fks' => [
                    'voucher_id' => 'accounting_vouchers',
                    'account_id' => 'accounting_accounts',
                ],
            ],
            [
                'name' => 'sms_package_orders',
                'scope' => 'atelier',
                'fks' => [],
                'restore' => false,
                'skip_columns' => ['requested_by_user_id', 'reviewed_by_user_id'],
            ],
        ];
    }

    /**
     * source_type سند → جدول عملیاتی برای remap هنگام بازگردانی.
     *
     * source_id سندهای opening / year_close / manual عدد ثابت یا تاریخ است، جدول عملیاتی ندارند.
     *
     * @return array<string, string>
     */
    public static function voucherSourceTables(): array
    {
        return [
            \App\Models\AccountingVoucher::SOURCE_PURCHASE => 'purchases',
            \App\Models\AccountingVoucher::SOURCE_INSTALLMENT_PAY => 'installments',
            \App\Models\AccountingVoucher::SOURCE_INSTALLMENT_PAYMENT => 'installment_payments',
            \App\Models\AccountingVoucher::SOURCE_DEBT_SETTLE => 'purchases',
            \App\Models\AccountingVoucher::SOURCE_DEBT_PAYMENT => 'purchase_debt_payments',
            \App\Models\AccountingVoucher::SOURCE_CHEQUE_CLEAR => 'cheques',
            \App\Models\AccountingVoucher::SOURCE_CHEQUE_TRANSFER => 'cheques',
            \App\Models\AccountingVoucher::SOURCE_BENEFICIARY_ADVANCE => 'beneficiary_advance_applications',
            \App\Models\AccountingVoucher::SOURCE_RECON_DEPOSIT => 'daily_shop_reconciliation_account_deposits',
            \App\Models\AccountingVoucher::SOURCE_ACCOUNT_TRANSFER => 'shop_account_transfers',
            \App\Models\AccountingVoucher::SOURCE_BALANCE_ADJUST => 'shop_account_balance_adjustments',
            \App\Models\AccountingVoucher::SOURCE_EXPENSE => 'expenses',
            \App\Models\AccountingVoucher::SOURCE_INVOICE => 'invoices',
            \App\Models\AccountingVoucher::SOURCE_INVOICE_VAT => 'invoices',
            \App\Models\AccountingVoucher::SOURCE_EXPENSE_VAT => 'expenses',
            \App\Models\AccountingVoucher::SOURCE_DOCUMENT_PAYMENT => 'document_payments',
            \App\Models\AccountingVoucher::SOURCE_PRODUCTION => 'productions',
            \App\Models\AccountingVoucher::SOURCE_INVENTORY_WASTE => 'inventory_wastes',
            \App\Models\AccountingVoucher::SOURCE_PURCHASE_RETURN => 'purchase_item_returns',
            \App\Models\AccountingVoucher::SOURCE_PAYROLL_PAYMENT => 'employee_payroll_payments',
            \App\Models\AccountingVoucher::SOURCE_MANUAL_TRADE => 'manual_trades',
            \App\Models\AccountingVoucher::SOURCE_INCOME => 'cheques',
            \App\Models\AccountingVoucher::SOURCE_PARTNER_SETTLEMENT => 'shop_partner_settlements',
            \App\Models\AccountingVoucher::SOURCE_PARTNER_CAPITAL => 'shop_partner_capital_movements',
        ];
    }
}
