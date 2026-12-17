<?php

namespace App\Console\Commands;

use App\Services\AccountingExpenseSyncService;
use Illuminate\Console\Command;

class AccountingSyncExpenses extends Command
{
    protected $signature = 'accounting:sync-expenses
        {atelier_id : شناسه فروشگاه}
        {--dry-run : فقط شمارش، بدون ثبت سند}
        {--all : همه هزینه‌ها را دوباره sync کن (برگشت+ثبت مجدد)}
        {--user=* : فقط این ثبت‌کننده‌ها (قابل تکرار)}
        {--limit=0 : سقف تعداد (۰ = همه)}';

    protected $description = 'پست/سینک سند حسابداری هزینه‌های بدون voucher فعال';

    public function handle(): int
    {
        $atelierId = (int) $this->argument('atelier_id');
        if ($atelierId <= 0) {
            $this->error('atelier_id نامعتبر است.');

            return 1;
        }

        $result = AccountingExpenseSyncService::syncMissing(
            $atelierId,
            (bool) $this->option('dry-run'),
            (array) $this->option('user'),
            (bool) $this->option('all'),
            max(0, (int) $this->option('limit'))
        );

        $prefix = $result['dry_run'] ? '[dry-run] ' : '';
        $this->info("{$prefix}فروشگاه {$atelierId}: {$result['total']} هزینه");

        foreach ($result['by_user'] as $name => $row) {
            $this->line("  - {$name}: {$row['cnt']} مورد / {$row['sum']}");
        }

        if ($result['dry_run']) {
            return 0;
        }

        $this->info("تمام شد — ok={$result['ok']} skip={$result['skip']} fail={$result['fail']}");
        foreach ($result['errors'] as $err) {
            $this->error("expense #{$err['id']}: {$err['message']}");
        }

        return $result['fail'] > 0 ? 1 : 0;
    }
}
