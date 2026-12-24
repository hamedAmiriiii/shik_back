<?php

namespace App\Console\Commands;

use App\Models\AccountingAccount;
use App\Models\AccountingVoucher;
use App\Services\AccountingReportService;
use App\Services\ChartOfAccountsSeeder;
use App\Services\ShopBackupTables;
use App\Services\ShopPermissionCatalog;
use Illuminate\Console\Command;
use RuntimeException;

class AccountingHealthCheck extends Command
{
    protected $signature = 'accounting:health-check {atelier_id}';

    protected $description = 'کنترل مرحله ۶: جداول، بذر، تراز، پرمیشن، بکاپ';

    public function handle(): int
    {
        $atelierId = (int) $this->argument('atelier_id');
        if ($atelierId <= 0) {
            $this->error('atelier_id نامعتبر است.');

            return 1;
        }

        $checks = [];
        $checks[] = $this->check(
            'جدول کدینگ',
            AccountingAccount::tableReady(),
            'accounting_accounts موجود است',
            'migration یا SQL مرحله ۱ را اجرا کنید'
        );
        $checks[] = $this->check(
            'جداول سند',
            AccountingVoucher::tablesReady(),
            'accounting_vouchers و accounting_lines موجودند',
            'migration یا SQL مرحله ۲ را اجرا کنید'
        );

        $seeded = false;
        if (AccountingAccount::tableReady()) {
            ChartOfAccountsSeeder::ensureForAtelier($atelierId);
            $codes = AccountingAccount::query()
                ->forAtelier($atelierId)
                ->whereIn('code', [
                    ChartOfAccountsSeeder::CODE_TILL,
                    ChartOfAccountsSeeder::CODE_POS,
                    ChartOfAccountsSeeder::CODE_EQUITY,
                    ChartOfAccountsSeeder::CODE_REVENUE,
                    ChartOfAccountsSeeder::CODE_AR,
                    ChartOfAccountsSeeder::CODE_RETAINED,
                ])
                ->pluck('code')
                ->all();
            $seeded = count($codes) === 6;
        }
        $checks[] = $this->check(
            'بذر درخت',
            $seeded,
            'حساب‌های قفل‌شده (۱۱۱۰۱، ۱۱۱۰۲، ۳۱۱، ۳۵، ۴۱۱، ۱۱۲۰۱) موجودند',
            'ChartOfAccountsSeeder برای این فروشگاه اجرا نشد'
        );

        $permOk = in_array('accounting', ShopPermissionCatalog::keys(), true);
        $checks[] = $this->check(
            'پرمیشن',
            $permOk,
            'کلید accounting در کاتالوگ است',
            'ShopPermissionCatalog کلید accounting ندارد'
        );

        $backupNames = array_column(ShopBackupTables::definitions(), 'name');
        $purchaseIdx = array_search('purchases', $backupNames, true);
        $voucherIdx = array_search('accounting_vouchers', $backupNames, true);
        $lineIdx = array_search('accounting_lines', $backupNames, true);
        $accountIdx = array_search('accounting_accounts', $backupNames, true);
        $sourceTables = array_values(ShopBackupTables::voucherSourceTables());
        $sourceOk = true;
        foreach ($sourceTables as $table) {
            if (! in_array($table, $backupNames, true)) {
                $sourceOk = false;
                break;
            }
        }
        $backupOk = ShopBackupTables::VERSION >= 4
            && $accountIdx !== false
            && $voucherIdx !== false
            && $lineIdx !== false
            && $purchaseIdx !== false
            && $voucherIdx > $purchaseIdx
            && $lineIdx > $voucherIdx
            && $sourceOk
            && in_array('oil_visits', $backupNames, true)
            && in_array('oil_products', $backupNames, true)
            && in_array('formal_invoice_seller_profiles', $backupNames, true)
            && in_array('user_credit_grants', $backupNames, true)
            && in_array('shop_campaigns', $backupNames, true)
            && in_array('shop_daily_ticket_counters', $backupNames, true)
            && in_array('shop_account_balance_adjustments', $backupNames, true)
            && in_array('consumable_materials', $backupNames, true)
            && in_array('proforma_invoices', $backupNames, true)
            && in_array('cheque_books', $backupNames, true)
            && in_array('beneficiary_advance_applications', $backupNames, true)
            && in_array('accounting_posting_maps', $backupNames, true)
            && in_array('moadian_documents', $backupNames, true)
            && in_array('employee_payroll_items', $backupNames, true);
        $checks[] = $this->check(
            'بکاپ',
            $backupOk,
            'نسخه ۴، دفتر، انبار مصرفی، پیش‌فاکتور، دسته چک، پیش‌پرداخت و مودیان در پشتیبان است',
            'تعریف پشتیبان حسابداری ناقص است'
        );

        $tbOk = false;
        $tbDetail = 'جداول سند آماده نیست';
        $bsOk = false;
        $bsDetail = 'جداول سند آماده نیست';
        if (AccountingAccount::tableReady() && AccountingVoucher::tablesReady()) {
            try {
                $tb = AccountingReportService::trialBalance($atelierId);
                $tbOk = (bool) ($tb['balanced'] ?? false);
                $tbDetail = $tbOk
                    ? 'گردش و مانده متوازن است'
                    : 'گردش یا مانده تراز آزمایشی نامتوازن است';
            } catch (RuntimeException $e) {
                $tbDetail = $e->getMessage();
            }
            try {
                $bs = AccountingReportService::balanceSheet($atelierId);
                $bsOk = (bool) ($bs['equation']['balanced'] ?? false);
                $bsDetail = $bsOk
                    ? 'دارایی = بدهی + سرمایه + سود جاری'
                    : 'معادله ترازنامه برقرار نیست';
            } catch (RuntimeException $e) {
                $bsDetail = $e->getMessage();
            }
        }
        $checks[] = $this->check('تراز آزمایشی', $tbOk, $tbDetail, $tbDetail);
        $checks[] = $this->check('ترازنامه', $bsOk, $bsDetail, $bsDetail);

        $this->table(['کنترل', 'وضعیت', 'شرح'], array_map(function (array $row) {
            return [
                $row['name'],
                $row['ok'] ? 'قبول' : 'رد',
                $row['detail'],
            ];
        }, $checks));

        $this->line('');
        $this->comment('سناریوی دستی روی فروشگاه خالی (فروش ساختگی روی فروشگاه زنده نزنید):');
        $this->line('1. فروش نقد');
        $this->line('2. فروش نسیه + تسویه');
        $this->line('3. فروش چک + وصول');
        $this->line('4. فروش اقساط + یک قسط بعد');
        $this->line('5. برگشت یک خط');
        $this->line('6. فاکتور خرید ماده + تولید + فروش تولید');
        $this->line('7. هزینه جاری از تنخواه');
        $this->line('8. تطبیق روزانه');
        $this->line('بعد از همه دوباره همین دستور را بزنید؛ تراز باید سبز بماند.');

        $ok = ! in_array(false, array_column($checks, 'ok'), true);

        return $ok ? 0 : 1;
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    protected function check(string $name, bool $ok, string $pass, string $fail): array
    {
        return [
            'name' => $name,
            'ok' => $ok,
            'detail' => $ok ? $pass : $fail,
        ];
    }
}
