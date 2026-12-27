<?php

namespace App\Services;

use App\Models\Installment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDebtPayment;
use App\Models\PurchaseItemReturn;
use App\Services\ShopSalesReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

class ShopDashboardService
{
    /**
     * خلاصهٔ صفحهٔ اصلی فروشگاه برای یک روز (پیش‌فرض: امروز تهران).
     */
    public static function summary(int $atelierId, ?Carbon $dateTehran = null): array
    {
        $dateTehran = ($dateTehran ?? Carbon::now())->copy()->setTimezone('Asia/Tehran');
        $metrics = self::metricsForSingleDay($atelierId, $dateTehran);
        $productsCount = Product::where('atelier_id', $atelierId)->count();

        return [
            'date' => $dateTehran->format('Y-m-d'),
            'date_jalali' => Jalalian::fromCarbon($dateTehran)->format('Y-m-d'),
            'products_count' => $productsCount,
            'today' => $metrics,
        ];
    }

    /**
     * فروش خالص به تفکیک روز — پیش‌فرض ۱۰ روز اخیر (شامل امروز).
     */
    public static function salesByDay(int $atelierId, int $days = 10): array
    {
        $days = max(1, min($days, 62));
        $end = Carbon::now('Asia/Tehran')->endOfDay();
        $start = Carbon::now('Asia/Tehran')->startOfDay()->subDays($days - 1);

        $buckets = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);
            $key = $day->format('Y-m-d');
            $buckets[$key] = self::emptyDayBucket($day);
        }

        $rangeStart = $start->format('Y-m-d H:i:s');
        $rangeEnd = $end->format('Y-m-d H:i:s');

        $with = ['installments', 'purchasedProducts', 'cheque'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }
        if (Schema::hasTable('purchase_item_returns')) {
            $with[] = 'itemReturns';
        }

        $purchases = Purchase::query()
            ->forAtelier($atelierId)
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->with($with)
            ->get();

        foreach ($purchases as $purchase) {
            $key = self::tehranDateKeyFromModel($purchase);
            if (! isset($buckets[$key])) {
                continue;
            }

            $lineSales = ShopSalesReportService::invoiceSalesAmount($purchase);
            if ($lineSales <= 0) {
                continue;
            }

            if ($purchase->isInstallment()) {
                $buckets[$key]['gross_sales'] += $lineSales;
            } elseif ($purchase->isDebt()) {
                $buckets[$key]['gross_sales'] += $lineSales;
            } elseif ($purchase->isCheque()) {
                $saleAmount = $lineSales;
                $buckets[$key]['gross_sales'] += $saleAmount;
                if (! $purchase->isChequeSettled()) {
                    $chequeAmount = $purchase->chequeAmount();
                    if ($chequeAmount <= 0) {
                        $chequeAmount = max(0, round(
                            ($saleAmount > 0 ? $saleAmount : $lineSales) - $purchase->immediatePaidAmount(),
                            2
                        ));
                    }
                    $buckets[$key]['uncollected_cheques'] = ($buckets[$key]['uncollected_cheques'] ?? 0) + $chequeAmount;
                }
            } else {
                $buckets[$key]['gross_sales'] += $lineSales;
            }

            [$card, $cash] = ShopSalesReportService::settlementForPurchase($purchase, $lineSales);
            $buckets[$key]['card_amount'] += $card;
            $buckets[$key]['cash_amount'] += $cash;

            if ($purchase->isInstallment()) {
                $buckets[$key]['uncollected_installments'] += (float) $purchase->installments
                    ->where('is_paid', false)
                    ->sum('amount');
            } elseif ($purchase->isDebt() && ! $purchase->isDebtSettled()) {
                $buckets[$key]['uncollected_debts'] = ($buckets[$key]['uncollected_debts'] ?? 0)
                    + $purchase->outstandingDebtAmount();
            }
            $buckets[$key]['purchases_count']++;
        }

        if (Schema::hasTable('purchase_item_returns')) {
            $returns = PurchaseItemReturn::query()
                ->forAtelier($atelierId)
                ->whereBetween('created_at', [$rangeStart, $rangeEnd])
                ->get(['return_sale_total', 'cash_refunded', 'created_at']);

            foreach ($returns as $returned) {
                $key = self::tehranDateKeyFromModel($returned);
                if (! isset($buckets[$key])) {
                    continue;
                }
                $buckets[$key]['total_returns'] += (float) $returned->return_sale_total;
                $buckets[$key]['cash_amount'] -= (float) ($returned->cash_refunded ?? 0);
            }
        }

        $paidInstallments = Installment::query()
            ->where('is_paid', true)
            ->where('installment_number', '>', 1)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$rangeStart, $rangeEnd])
            ->whereHas('purchase', fn ($q) => $q->forAtelier($atelierId))
            ->get(['amount', 'paid_at']);

        foreach ($paidInstallments as $installment) {
            $key = Carbon::parse($installment->getRawOriginal('paid_at'))
                ->setTimezone('Asia/Tehran')
                ->format('Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['installments_collected'] += (float) $installment->amount;
        }

        $paidDebts = Purchase::query()
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('is_debt_settled', true)
            ->whereNotNull('debt_settled_at')
            ->whereBetween('debt_settled_at', [$rangeStart, $rangeEnd])
            ->when(Schema::hasTable('purchase_debt_payments'), function ($q) {
                $q->whereDoesntHave('debtPayments');
            })
            ->get(['id', 'debt_settled_at', 'debt_settled_card_amount', 'debt_settled_cash_amount']);

        $debtPayments = collect();
        if (Schema::hasTable('purchase_debt_payments')) {
            $debtPayments = PurchaseDebtPayment::query()
                ->whereNotNull('paid_at')
                ->whereBetween('paid_at', [$rangeStart, $rangeEnd])
                ->whereHas('purchase', fn ($q) => $q->forAtelier($atelierId)->where('payment_type', 'debt'))
                ->get(['id', 'purchase_id', 'card_amount', 'cash_amount', 'paid_at']);
        }

        $nets = ShopSalesReportService::netDebtCollectionAmounts(
            $paidDebts->pluck('id')->merge($debtPayments->pluck('purchase_id'))->all()
        );

        foreach ($paidDebts as $debtPurchase) {
            $key = Carbon::parse($debtPurchase->getRawOriginal('debt_settled_at'))
                ->setTimezone('Asia/Tehran')
                ->format('Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['debts_collected'] = ($buckets[$key]['debts_collected'] ?? 0)
                + ($nets['legacy'][(int) $debtPurchase->id]
                    ?? round((float) $debtPurchase->debt_settled_card_amount + (float) $debtPurchase->debt_settled_cash_amount, 2));
        }

        foreach ($debtPayments as $debtPayment) {
            $key = Carbon::parse($debtPayment->getRawOriginal('paid_at'))
                ->setTimezone('Asia/Tehran')
                ->format('Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['debts_collected'] = ($buckets[$key]['debts_collected'] ?? 0)
                + ($nets['payments'][(int) $debtPayment->id]
                    ?? round((float) $debtPayment->card_amount + (float) $debtPayment->cash_amount, 2));
        }

        $clearedChequePurchases = Purchase::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('payment_type', 'cheque')->orWhereNotNull('cheque_id');
            })
            ->whereHas('cheque', function ($q) use ($rangeStart, $rangeEnd) {
                $q->where('status', \App\Models\Cheque::STATUS_CLEARED)
                    ->whereNotNull('cleared_at')
                    ->whereBetween('cleared_at', [$rangeStart, $rangeEnd]);
            })
            ->with(['purchasedProducts', 'cheque'])
            ->get();

        foreach ($clearedChequePurchases as $chequePurchase) {
            $clearedAt = $chequePurchase->cheque->getRawOriginal('cleared_at')
                ?? $chequePurchase->cheque->attributes['cleared_at'] ?? null;
            if (! $clearedAt) {
                continue;
            }
            $key = Carbon::parse($clearedAt)->setTimezone('Asia/Tehran')->format('Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }
            $amount = $chequePurchase->payableAmount();
            if ($amount <= 0) {
                $amount = (float) $chequePurchase->total_amount;
            }
            $buckets[$key]['cheques_collected'] = ($buckets[$key]['cheques_collected'] ?? 0) + $amount;
        }

        $daily = [];
        $periodTotalSales = 0.0;
        foreach ($buckets as $row) {
            $row['gross_sales'] = (float) $row['gross_sales'];
            $row['total_sales'] = round((float) $row['gross_sales'] - (float) $row['total_returns'], 2);
            $row['cash_amount'] = round((float) $row['cash_amount'], 2);
            $row['card_amount'] = round((float) $row['card_amount'], 2);
            $row['cash_and_card_total'] = (float) ($row['card_amount'] + $row['cash_amount']);
            $row['total_collected'] = (float) ($row['cash_and_card_total'] + $row['installments_collected'] + ($row['debts_collected'] ?? 0) + ($row['cheques_collected'] ?? 0));
            $row['uncollected_cheques'] = (float) ($row['uncollected_cheques'] ?? 0);
            // اثر خالص روی موجودی نقدی روز: فروش آمده، ولی چک وصول‌نشده موجودی را منفی می‌کند
            $row['cash_account_effect'] = (float) ($row['total_sales'] - (2 * $row['uncollected_cheques']));
            $periodTotalSales += $row['total_sales'];
            $daily[] = $row;
        }

        return [
            'days' => $days,
            'from_date' => $start->format('Y-m-d'),
            'to_date' => $end->format('Y-m-d'),
            'from_date_jalali' => Jalalian::fromCarbon($start)->format('Y-m-d'),
            'to_date_jalali' => Jalalian::fromCarbon($end)->format('Y-m-d'),
            'period_total_sales' => (float) $periodTotalSales,
            'total_uncollected_installments' => ShopSalesReportService::totalUncollectedInstallments($atelierId),
            'total_uncollected_debts' => ShopSalesReportService::totalUncollectedDebts($atelierId),
            'total_uncollected_cheques' => ShopSalesReportService::totalUncollectedCheques($atelierId),
            'daily' => $daily,
        ];
    }

    protected static function metricsForSingleDay(int $atelierId, Carbon $dateTehran): array
    {
        $report = ShopSalesReportService::salesAndProfitForDate($atelierId, $dateTehran);

        $purchasesCount = Purchase::query()
            ->forAtelier($atelierId)
            ->whereDate('created_at', $dateTehran->format('Y-m-d'))
            ->count();

        return [
            'total_sales' => $report['sales'],
            'gross_sales' => $report['gross_sales'],
            'total_returns' => $report['returns'],
            'total_profit' => $report['profit'],
            'credit_earned_from_purchases' => $report['credit_earned_from_purchases'],
            'manual_credit_granted' => $report['manual_credit_granted'],
            'total_credit_granted' => $report['total_credit_granted'],
            'card_amount' => $report['card_amount'],
            'cash_amount' => $report['cash_amount'],
            'cash_and_card_total' => $report['cash_and_card_total'],
            'installments_collected' => $report['installments_collected'],
            'debts_collected' => $report['debts_collected'] ?? 0,
            'cheques_collected' => $report['cheques_collected'] ?? 0,
            'cheque_payments' => $report['cheque_payments'] ?? 0,
            'total_collected' => $report['total_collected'],
            'uncollected_installments' => $report['uncollected_installments'],
            'uncollected_debts' => $report['uncollected_debts'] ?? 0,
            'uncollected_cheques' => $report['uncollected_cheques'] ?? 0,
            'open_cheques' => $report['open_cheques'] ?? 0,
            'credit_used_total' => $report['credit_used_total'],
            'settlement_total' => $report['settlement_total'],
            'purchases_count' => $purchasesCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function emptyDayBucket(Carbon $day): array
    {
        return [
            'date' => $day->format('Y-m-d'),
            'date_jalali' => Jalalian::fromCarbon($day)->format('Y-m-d'),
            'total_sales' => 0.0,
            'gross_sales' => 0.0,
            'total_returns' => 0.0,
            'card_amount' => 0.0,
            'cash_amount' => 0.0,
            'cash_and_card_total' => 0.0,
            'installments_collected' => 0.0,
            'debts_collected' => 0.0,
            'cheques_collected' => 0.0,
            'total_collected' => 0.0,
            'uncollected_installments' => 0.0,
            'uncollected_debts' => 0.0,
            'uncollected_cheques' => 0.0,
            'cash_account_effect' => 0.0,
            'purchases_count' => 0,
        ];
    }

    protected static function tehranDateKeyFromModel(object $model): string
    {
        $raw = $model->getRawOriginal('created_at');

        return Carbon::parse($raw)->setTimezone('Asia/Tehran')->format('Y-m-d');
    }
}
