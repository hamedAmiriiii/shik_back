<?php

namespace App\Console\Commands;

use App\Models\AccountingVoucher;
use App\Models\Expense;
use App\Services\AccountingDocumentPoster;
use App\Services\CustomerCreditExpenseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * سند حسابداری هزینه‌هایی که هنوز voucher فعال ندارند را می‌سازد.
 * برای واردات اکسل / هزینه‌های قدیمی بدون پست.
 */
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

        $dryRun = (bool) $this->option('dry-run');
        $all = (bool) $this->option('all');
        $limit = max(0, (int) $this->option('limit'));
        $users = array_values(array_filter(array_map('strval', (array) $this->option('user'))));

        $query = Expense::query()->where('atelier_id', $atelierId)->orderBy('id');

        if (Schema::hasColumn('expenses', 'credit_source')) {
            $query->where(function ($q) {
                $q->whereNull('credit_source')
                    ->orWhereNotIn('credit_source', [
                        CustomerCreditExpenseService::SOURCE_LOYALTY,
                        CustomerCreditExpenseService::SOURCE_RETURN,
                    ]);
            });
        }

        if ($users) {
            $query->whereIn('user_name', $users);
        }

        if (! $all) {
            $postedIds = AccountingVoucher::query()
                ->forAtelier($atelierId)
                ->posted()
                ->where('source_type', AccountingVoucher::SOURCE_EXPENSE)
                ->whereNull('reverses_voucher_id')
                ->pluck('source_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($postedIds) {
                $query->whereNotIn('id', $postedIds);
            }
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        $expenses = $query->get();
        $total = $expenses->count();
        $this->info(($dryRun ? '[dry-run] ' : '')."فروشگاه {$atelierId}: {$total} هزینه برای سینک");

        if ($total === 0) {
            return 0;
        }

        if ($dryRun) {
            $byUser = $expenses->groupBy(fn ($e) => (string) ($e->user_name ?: '(خالی)'))
                ->map(fn ($rows) => [
                    'cnt' => $rows->count(),
                    'sum' => round($rows->sum(fn ($e) => (float) $e->amount), 0),
                ]);
            foreach ($byUser as $name => $row) {
                $this->line("  - {$name}: {$row['cnt']} مورد / {$row['sum']}");
            }

            return 0;
        }

        $ok = 0;
        $fail = 0;
        $skip = 0;
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach ($expenses as $expense) {
            try {
                $voucher = AccountingDocumentPoster::syncExpense(
                    $expense->fresh(['payments', 'accountingAccount'])
                );
                if ($voucher) {
                    $ok++;
                } else {
                    $skip++;
                }
            } catch (Throwable $e) {
                $fail++;
                $this->newLine();
                $this->error("expense #{$expense->id}: ".$e->getMessage());
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("تمام شد — ok={$ok} skip={$skip} fail={$fail}");

        return $fail > 0 ? 1 : 0;
    }
}
