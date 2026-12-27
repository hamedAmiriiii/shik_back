<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\EmployeePayroll;
use App\Models\EmployeePayrollItem;
use App\Models\Purchase;
use App\Models\PurchaseDebtPayment;
use App\Models\ShopEmployee;
use App\Tools\PhoneTools;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use RuntimeException;

class PayrollDebtDeductionService
{
    public const NOTE_PREFIX = 'debt_offset:';

    /**
     * فهرست فاکتورهای نسیه تسویه‌نشده کارمند بر اساس شماره تماس.
     *
     * @return array{
     *   employee_id: int,
     *   phone: ?string,
     *   debt_count: int,
     *   total_debt_amount: float,
     *   purchases: list<array{
     *     id: int,
     *     created_at_jalali: ?string,
     *     total_amount: float,
     *     paid_amount: float,
     *     outstanding_amount: float,
     *     items_summary: string
     *   }>
     * }
     */
    public static function unpaidDebtsForEmployee(int $atelierId, ShopEmployee $employee): array
    {
        $phones = self::employeePhoneCandidates($employee);
        $displayPhone = $phones[0] ?? null;

        if ($phones === [] || ! Schema::hasTable('purchases') || ! Schema::hasColumn('purchases', 'is_debt_settled')) {
            return [
                'employee_id' => (int) $employee->id,
                'phone' => $displayPhone,
                'debt_count' => 0,
                'total_debt_amount' => 0.0,
                'purchases' => [],
            ];
        }

        $with = ['purchasedProducts.product'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }

        $rows = Purchase::query()
            ->with($with)
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('is_debt_settled', false)
            ->whereIn('phone', $phones)
            ->where('total_amount', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $purchases = [];
        $total = 0.0;

        foreach ($rows as $purchase) {
            $outstanding = round($purchase->outstandingDebtAmount(), 2);
            if ($outstanding < 0.01) {
                continue;
            }

            $total += $outstanding;
            $createdAt = $purchase->getRawOriginal('created_at') ?: $purchase->created_at;
            $jalaliDate = $createdAt
                ? Jalalian::fromCarbon(Carbon::parse($createdAt)->setTimezone('Asia/Tehran'))->format('Y/m/d')
                : null;

            $itemsSummary = $purchase->purchasedProducts
                ->map(function ($line) {
                    $name = trim((string) ($line->product?->name ?? $line->product_name ?? ''));
                    if ($name === '') {
                        $name = 'کالا';
                    }
                    $qty = (float) ($line->quantity ?? 1);
                    $qtyStr = abs($qty - round($qty)) < 0.001
                        ? (string) (int) round($qty)
                        : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

                    return $qty > 1 ? $name.' × '.$qtyStr : $name;
                })
                ->filter()
                ->take(4)
                ->implode('، ');

            $purchases[] = [
                'id' => (int) $purchase->id,
                'created_at_jalali' => $jalaliDate,
                'total_amount' => round((float) $purchase->payableAmount(), 2),
                'paid_amount' => round($purchase->recordedDebtPaymentsAmount(), 2),
                'outstanding_amount' => $outstanding,
                'items_summary' => $itemsSummary,
            ];
        }

        return [
            'employee_id' => (int) $employee->id,
            'phone' => $displayPhone,
            'debt_count' => count($purchases),
            'total_debt_amount' => round($total, 2),
            'purchases' => $purchases,
        ];
    }

    /**
     * کسر نسیه تسویه‌نشده کارمند از فیش حقوقی به‌صورت یک ردیف کسر + تسویه فاکتورهای نسیه + سند حسابداری تهاتر.
     *
     * @return ?array{
     *   item_id: int,
     *   deducted_amount: float,
     *   settled_count: int,
     *   remaining_debt_amount: float,
     *   purchase_ids: list<int>
     * }
     */
    public static function deductForPayroll(
        EmployeePayroll $payroll,
        ShopEmployee $employee,
        ?float $requestedAmount = null
    ): ?array {
        if (! Schema::hasTable('employee_payroll_items')) {
            throw new RuntimeException('جدول ردیف‌های فیش حقوقی در پایگاه داده یافت نشد.');
        }

        if (
            ! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'payroll_deduction_amount')
            || ! Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')
        ) {
            throw new RuntimeException(
                'برای کسر نسیه از حقوق، ابتدا فایل SQL/migration افزودن ستون‌های کسر حقوق به جدول purchase_debt_payments باید اجرا شود.'
            );
        }

        $phones = self::employeePhoneCandidates($employee);
        if ($phones === [] || ! Schema::hasColumn('purchases', 'is_debt_settled')) {
            return null;
        }

        return DB::transaction(function () use ($payroll, $employee, $phones, $requestedAmount) {
            $atelierId = (int) $payroll->atelier_id;
            $payroll = $payroll->fresh(['payments', 'items']) ?? $payroll;

            // سقف کسر نباید از ماندهٔ قابل پرداخت فیش بیشتر شود (مساعده‌های پرداخت‌شده محفوظ می‌ماند)
            $availableSalary = max(0.0, round((float) $payroll->salary_amount - $payroll->totalPaid(), 0));
            if ($availableSalary < 1.0) {
                return null;
            }

            $purchases = Purchase::query()
                ->forAtelier($atelierId)
                ->where('payment_type', 'debt')
                ->where('is_debt_settled', false)
                ->whereIn('phone', $phones)
                ->where('total_amount', '>', 0)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($purchases->isEmpty()) {
                return null;
            }

            $candidates = [];
            $totalOutstanding = 0.0;
            foreach ($purchases as $purchase) {
                $purchase->unsetRelation('debtPayments');
                $outstanding = round($purchase->outstandingDebtAmount(), 2);
                if ($outstanding < 0.01) {
                    continue;
                }
                $candidates[] = ['purchase' => $purchase, 'outstanding' => $outstanding];
                $totalOutstanding += $outstanding;
            }

            $totalOutstanding = round($totalOutstanding, 2);
            if ($totalOutstanding < 0.01) {
                return null;
            }

            $budget = min($totalOutstanding, $availableSalary);
            if ($requestedAmount !== null && $requestedAmount > 0) {
                $budget = min($budget, round($requestedAmount, 2));
            }
            $budget = round($budget, 2);

            if ($budget < 0.01) {
                return null;
            }

            $allocations = [];
            $remainingBudget = $budget;
            foreach ($candidates as $entry) {
                if ($remainingBudget < 0.01) {
                    break;
                }
                $take = round(min($remainingBudget, $entry['outstanding']), 2);
                if ($take < 0.01) {
                    continue;
                }
                $allocations[] = [
                    'purchase' => $entry['purchase'],
                    'amount' => $take,
                ];
                $remainingBudget = round($remainingBudget - $take, 2);
            }

            if ($allocations === []) {
                return null;
            }

            $totalDeducted = round(array_sum(array_column($allocations, 'amount')), 2);
            $purchaseIds = array_map(fn ($a) => (int) $a['purchase']->id, $allocations);

            $title = count($purchaseIds) === 1
                ? 'کسر نسیه فروشگاه (فاکتور #'.$purchaseIds[0].')'
                : 'کسر نسیه فروشگاه ('.count($purchaseIds).' فاکتور)';

            $item = $payroll->items()->create([
                'atelier_id' => $atelierId,
                'item_type' => EmployeePayrollItem::TYPE_DEDUCTION,
                'title' => $title,
                'amount' => $totalDeducted,
                'is_auto' => false,
                'sort_order' => 0,
                'note' => self::NOTE_PREFIX.implode(',', $purchaseIds),
            ]);

            $hasBatchColumn = Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id');
            $batchId = ($hasBatchColumn && count($allocations) > 1)
                ? 'payroll_item_'.$item->id
                : null;

            $periodLabel = $payroll->payroll_year.'/'.str_pad((string) $payroll->payroll_month, 2, '0', STR_PAD_LEFT);
            $paymentNote = 'کسر از حقوق '.$periodLabel.' — '.$employee->name;
            $postingDateYmd = $payroll->expenseDateForPosting();
            $postingPaidAt = Carbon::createFromFormat('Y-m-d', $postingDateYmd, 'Asia/Tehran')->setTime(12, 0, 0);
            $nowTehran = Carbon::now('Asia/Tehran');
            $settledCount = 0;

            foreach ($allocations as $alloc) {
                /** @var Purchase $purchase */
                $purchase = $alloc['purchase'];
                $take = (float) $alloc['amount'];

                // تاریخ سند تهاتر با تاریخ هزینه حقوق همان ماه هم‌تراز است (اصل تطابق دوره مالی)؛
                // ولی اگر خود فاکتور فروش بعد از آن تاریخ ثبت شده باشد، تاریخ تسویه قبل از تاریخ فروش نمی‌افتد.
                $paidAt = $postingPaidAt->copy();
                $purchaseRawCreated = $purchase->getRawOriginal('created_at') ?: $purchase->created_at;
                if ($purchaseRawCreated) {
                    $purchaseCreatedTehran = Carbon::parse($purchaseRawCreated)->timezone('Asia/Tehran');
                    if ($purchaseCreatedTehran->toDateString() > $paidAt->toDateString()) {
                        $paidAt = $nowTehran->gt($purchaseCreatedTehran)
                            ? $nowTehran->copy()
                            : $purchaseCreatedTehran->copy();
                    }
                }

                $paymentPayload = [
                    'purchase_id' => $purchase->id,
                    'shop_account_id' => null,
                    'card_amount' => 0,
                    'cash_amount' => 0,
                    'payroll_deduction_amount' => $take,
                    'employee_payroll_item_id' => $item->id,
                    'note' => $paymentNote,
                    'paid_at' => $paidAt,
                ];
                if (Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
                    $paymentPayload['cheque_id'] = null;
                }
                if (Schema::hasColumn('purchase_debt_payments', 'cheque_amount')) {
                    $paymentPayload['cheque_amount'] = 0;
                }
                if ($hasBatchColumn && $batchId !== null) {
                    $paymentPayload['settlement_batch_id'] = $batchId;
                }

                $payment = PurchaseDebtPayment::create($paymentPayload);

                $purchase->unsetRelation('debtPayments');
                $fullySettled = $purchase->outstandingDebtAmount() <= 0.02;
                if ($fullySettled) {
                    $purchase->update([
                        'is_debt_settled' => true,
                        'debt_settled_at' => $paidAt,
                    ]);
                    $settledCount++;
                }

                AccountingSalePoster::postDebtPayment($payment);
            }

            app(PayrollSalaryService::class)->recomputePayrollTotals($payroll);

            return [
                'item_id' => (int) $item->id,
                'deducted_amount' => $totalDeducted,
                'settled_count' => $settledCount,
                'remaining_debt_amount' => round(max(0, $totalOutstanding - $totalDeducted), 2),
                'purchase_ids' => $purchaseIds,
            ];
        });
    }

    public static function hasLinkedDebtPayments(EmployeePayrollItem $item): bool
    {
        if (
            ! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')
        ) {
            return false;
        }

        return PurchaseDebtPayment::query()
            ->where('employee_payroll_item_id', $item->id)
            ->exists();
    }

    /**
     * برگشت پرداخت‌های نسیه و سند حسابداری متصل به یک ردیف کسر حقوق (هنگام حذف ردیف یا حذف فیش).
     */
    public static function reverseForItem(EmployeePayrollItem $item): void
    {
        if (
            ! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')
        ) {
            return;
        }

        $payments = PurchaseDebtPayment::query()
            ->where('employee_payroll_item_id', $item->id)
            ->lockForUpdate()
            ->get();

        if ($payments->isEmpty()) {
            return;
        }

        $atelierId = (int) $item->atelier_id;
        $affectedPurchaseIds = [];

        foreach ($payments as $payment) {
            $affectedPurchaseIds[] = (int) $payment->purchase_id;

            if ($atelierId > 0 && AccountingLedger::ready()) {
                AccountingVoucherService::reversePostedIfAny(
                    $atelierId,
                    AccountingVoucher::SOURCE_DEBT_PAYMENT,
                    (int) $payment->id
                );
            }

            $payment->delete();
        }

        $affectedPurchaseIds = array_values(array_unique(array_filter($affectedPurchaseIds)));
        foreach ($affectedPurchaseIds as $purchaseId) {
            $purchase = Purchase::query()->where('id', $purchaseId)->lockForUpdate()->first();
            if (! $purchase || ! $purchase->isDebt()) {
                continue;
            }

            $purchase->unsetRelation('debtPayments');
            $remaining = $purchase->outstandingDebtAmount();
            $stillSettled = $remaining <= 0.02;

            if ((bool) $purchase->is_debt_settled !== $stillSettled) {
                $purchase->update([
                    'is_debt_settled' => $stillSettled,
                    'debt_settled_at' => $stillSettled ? ($purchase->debt_settled_at ?? now()) : null,
                ]);
            }
        }
    }

    /**
     * @return list<string>
     */
    protected static function employeePhoneCandidates(ShopEmployee $employee): array
    {
        $raw = trim((string) ($employee->phone ?? ''));
        if ($raw === '') {
            return [];
        }

        $normalized = PhoneTools::normalizeIranPhone($raw);
        $list = [];
        if ($normalized !== null && $normalized !== '') {
            $list[] = $normalized;
        }
        if ($raw !== '' && ! in_array($raw, $list, true)) {
            $list[] = $raw;
        }

        return $list;
    }
}
