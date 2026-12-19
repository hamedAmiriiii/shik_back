<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\Expense;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * هزینه‌های نسیهٔ «پرداخت‌شده از جیب صاحب / سرمایه اولیه» را
 * از بدهی ذینفع به سرمایه (۳۱۱) منتقل می‌کند — بدون حرکت نقد صندوق.
 */
class AccountingOwnerCreditCapitalService
{
    /** balance_adjust: اجازه ثبت روی 21101 والد (مثل سند خودکار هزینه) */
    public const SOURCE_TYPE = AccountingVoucher::SOURCE_BALANCE_ADJUST;

    public const SOURCE_ID_BASE = 480001;

    /**
     * @param  array<int, string>  $userNames
     * @return array{
     *   dry_run: bool,
     *   expense_count: int,
     *   total_amount: float,
     *   by_user: array<string, array{cnt:int, sum:float}>,
     *   voucher_id: ?int,
     *   already_done: bool,
     *   message: string
     * }
     */
    public static function convert(int $atelierId, array $userNames, bool $dryRun = false): array
    {
        if ($atelierId <= 0) {
            throw new RuntimeException('فروشگاه نامعتبر است.');
        }
        if (! AccountingLedger::ready()) {
            throw new RuntimeException('جدول سند حسابداری آماده نیست.');
        }

        $userNames = array_values(array_filter(array_map(
            static fn ($n) => trim((string) $n),
            $userNames
        )));
        if ($userNames === []) {
            throw new RuntimeException('حداقل یک ثبت‌کننده لازم است.');
        }

        ChartOfAccountsSeeder::ensureForAtelier($atelierId);

        // هر دسته ثبت‌کننده source_id جدا دارد تا تبدیل اکسل جلوی دسته‌های بعدی را نگیرد.
        $sourceId = self::sourceIdFor($atelierId, $userNames);
        $existing = AccountingVoucherService::findPosted(
            $atelierId,
            self::SOURCE_TYPE,
            $sourceId
        );

        $query = Expense::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('user_name', $userNames)
            ->where('payment_status', DocumentPaymentService::STATUS_UNPAID);

        if (Schema::hasColumn('expenses', 'payment_method')) {
            $query->where(function ($q) {
                $q->where('payment_method', DocumentPaymentService::METHOD_CREDIT)
                    ->orWhereNull('payment_method');
            });
        }

        $expenses = $query->orderBy('id')->get();
        $byUser = [];
        $total = 0.0;
        foreach ($expenses as $expense) {
            $name = (string) ($expense->user_name ?: '(خالی)');
            if (! isset($byUser[$name])) {
                $byUser[$name] = ['cnt' => 0, 'sum' => 0.0];
            }
            $amt = round((float) $expense->amount, 2);
            $byUser[$name]['cnt']++;
            $byUser[$name]['sum'] = round($byUser[$name]['sum'] + $amt, 0);
            $total = round($total + $amt, 2);
        }

        if ($existing) {
            return [
                'dry_run' => $dryRun,
                'expense_count' => $expenses->count(),
                'total_amount' => $total,
                'by_user' => $byUser,
                'voucher_id' => (int) $existing->id,
                'already_done' => true,
                'message' => 'این تبدیل قبلاً ثبت شده است.',
            ];
        }

        if ($dryRun || $expenses->isEmpty() || $total < 0.01) {
            return [
                'dry_run' => $dryRun,
                'expense_count' => $expenses->count(),
                'total_amount' => $total,
                'by_user' => $byUser,
                'voucher_id' => null,
                'already_done' => false,
                'message' => $expenses->isEmpty()
                    ? 'هزینه نسیه unpaid برای این ثبت‌کننده‌ها پیدا نشد.'
                    : "dry-run: {$expenses->count()} هزینه / {$total}",
            ];
        }

        $apId = AccountingLedger::mapped($atelierId, 'document_payment.ap');
        $equityId = AccountingLedger::mapped($atelierId, 'opening.equity');
        $today = Carbon::now('Asia/Tehran')->toDateString();

        try {
            $voucher = DB::transaction(function () use (
                $atelierId,
                $expenses,
                $total,
                $apId,
                $equityId,
                $today,
                $sourceId,
                $userNames
            ) {
                // بدهکار همان 21101 که سند هزینه بستانکار کرده (حتی اگر والد باشد)
                $voucher = AccountingVoucherService::post(
                    $atelierId,
                    $today,
                    'تبدیل نسیه واردات به سرمایه صاحب — '.implode('، ', $userNames),
                    self::SOURCE_TYPE,
                    $sourceId,
                    [
                        [
                            'account_id' => $apId,
                            'debit' => $total,
                            'credit' => 0,
                            'description' => 'بستن بدهی ذینفع (پرداخت از سرمایه اولیه)',
                        ],
                        [
                            'account_id' => $equityId,
                            'debit' => 0,
                            'credit' => $total,
                            'description' => 'افزایش سرمایه صاحب فروشگاه',
                        ],
                    ]
                );

                $ids = $expenses->pluck('id')->all();
                Expense::query()
                    ->where('atelier_id', $atelierId)
                    ->whereIn('id', $ids)
                    ->update([
                        'payment_status' => DocumentPaymentService::STATUS_PAID,
                        'paid_at' => $today,
                        'updated_at' => now(),
                    ]);

                if (Schema::hasTable('document_payments')) {
                    DB::table('document_payments')
                        ->where('atelier_id', $atelierId)
                        ->whereIn('expense_id', $ids)
                        ->where('settled', 0)
                        ->update([
                            'settled' => 1,
                            'updated_at' => now(),
                        ]);
                }

                return $voucher;
            });
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        return [
            'dry_run' => false,
            'expense_count' => $expenses->count(),
            'total_amount' => $total,
            'by_user' => $byUser,
            'voucher_id' => (int) $voucher->id,
            'already_done' => false,
            'message' => "تبدیل شد — {$expenses->count()} هزینه / {$total} به سرمایه ۳۱۱",
        ];
    }

    /**
     * @param  array<int, string>  $userNames
     */
    public static function sourceIdFor(int $atelierId, array $userNames): int
    {
        $sorted = array_values($userNames);
        sort($sorted, SORT_STRING);

        // دستهٔ اولیه اکسل همان source_id قبلی را نگه می‌دارد (idempotent با سند 15584)
        $excel = ['واردات اکسل شخصی', 'واردات اکسل لیست هزینه‌ها'];
        sort($excel, SORT_STRING);
        if ($sorted === $excel) {
            return self::SOURCE_ID_BASE + ($atelierId % 100000);
        }

        $digest = (int) sprintf('%u', crc32(implode("\n", $sorted)));

        return self::SOURCE_ID_BASE + 100000 + ($digest % 80000);
    }
}
