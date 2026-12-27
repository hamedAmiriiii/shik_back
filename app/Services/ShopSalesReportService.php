<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Installment;
use App\Models\ManualTrade;
use App\Models\Purchase;
use App\Models\PurchaseDebtPayment;
use App\Models\PurchaseItemReturn;
use App\Models\ReturnedProduct;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

class ShopSalesReportService
{
    /**
     * فروش، سود و وصول در بازه (تایم‌زون تهران).
     * فروش روز فاکتور ناخالص می‌ماند؛ برگشت در روز خودش از خالص کم می‌شود.
     *
     * @return array<string, float>
     */
    public static function salesAndProfitForRange(
        int $atelierId,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $startString = $startDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i:s');
        $endString = $endDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i:s');
        $startDay = $startDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d');
        $endDay = $endDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d');

        $with = ['purchasedProducts', 'installments', 'cheque'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }
        if (Schema::hasTable('purchase_item_returns')) {
            $with[] = 'itemReturns';
        }
        $purchasesQuery = Purchase::with($with)
            ->forAtelier($atelierId);

        // برای یک روز تقویمی، whereDate پایدارتر از whereBetween روی datetime است
        if ($startDay === $endDay) {
            $purchasesQuery->whereDate('created_at', $startDay);
        } else {
            $purchasesQuery->whereBetween('created_at', [$startString, $endString]);
        }

        $purchases = $purchasesQuery->get();

        $totalSales = 0.0;
        $totalPurchase = 0.0;
        $creditEarnedFromPurchases = 0.0;
        $cardAmount = 0.0;
        $cashAmount = 0.0;
        $creditUsedTotal = 0.0;
        $creditCost = 0.0;
        $uncollectedFromPeriodSales = 0.0;
        $uncollectedPeriodDebts = 0.0;
        $discountGiven = 0.0;
        // مبلغ «پرداخت چکی» در تسویه (هنوز نقد نشده) — فقط برای موجودی عملیاتی
        $chequePayments = 0.0;

        foreach ($purchases as $purchase) {
            $snapshot = PurchaseSaleSnapshot::forPurchase($purchase);
            $invoiceSales = (float) $snapshot['original_sales'];
            if ($invoiceSales <= 0) {
                continue;
            }

            $discountGiven += self::discountGivenForPurchase($purchase);
            $lineCost = (float) $snapshot['original_cost'];

            if ($purchase->isInstallment()) {
                $totalSales += $invoiceSales;
                $totalPurchase += $lineCost;
            } elseif ($purchase->isDebt()) {
                $totalSales += $invoiceSales;
                $totalPurchase += $lineCost;
                $uncollectedPeriodDebts += $purchase->outstandingDebtAmount($endString);
            } elseif ($purchase->isCheque()) {
                $saleAmount = $invoiceSales;
                $chequeAmount = $purchase->chequeAmount();
                if ($chequeAmount <= 0) {
                    $chequeAmount = max(0, round($saleAmount - $purchase->immediatePaidAmount(), 2));
                }

                $totalSales += $saleAmount;
                $totalPurchase += $lineCost;
                if (! self::isChequeClearedAsOf($purchase, $endString)) {
                    $chequePayments += $chequeAmount;
                }
            } else {
                $totalSales += $invoiceSales;
                $totalPurchase += $lineCost;
            }

            $creditEarnedFromPurchases += (float) $snapshot['original_credit_earned'];
            $used = (float) $snapshot['original_credit_used'];
            $creditUsedTotal += $used;
            $funded = CustomerCreditExpenseService::returnFundedForPurchase($atelierId, (int) $purchase->id);
            $creditCost += CustomerCreditExpenseService::loyaltyPortion($used, $funded);

            [$card, $cash] = self::settlementForPurchase($purchase, $invoiceSales);
            $cardAmount += $card;
            $cashAmount += $cash;

            if ($purchase->isInstallment()) {
                $uncollectedFromPeriodSales += (float) $purchase->installments
                    ->where('is_paid', false)
                    ->sum('amount');
            }
        }

        $openDebts = self::openDebtsAsOf($atelierId, $endDate);
        $openCheques = self::openChequeSalesAsOf($atelierId, $endDate);

        $installmentsCollected = self::installmentsCollectedInRange($atelierId, $startString, $endString);
        $debtsCollected = self::debtsCollectedInRange($atelierId, $startString, $endString);
        $chequesCollected = self::chequesCollectedInRange($atelierId, $startString, $endString);

        $returnImpact = self::returnsImpactInRange($atelierId, $startString, $endString, $startDay, $endDay);
        $totalReturns = (float) $returnImpact['sales'];
        $cashAmount = round($cashAmount - (float) $returnImpact['cash_refunded'], 2);
        $cardAmount = round($cardAmount - (float) $returnImpact['pos_refunded'], 2);

        $grossSales = round($totalSales, 2);
        $netSales = round($grossSales - $totalReturns, 2);
        $netPurchase = round($totalPurchase - (float) $returnImpact['cost'], 2);
        $cashAndCardTotal = round($cardAmount + $cashAmount, 2);
        $settlementTotal = round($cashAndCardTotal + $creditUsedTotal + $installmentsCollected + $debtsCollected + $chequesCollected, 2);
        $totalCollected = $cashAndCardTotal + $installmentsCollected + $debtsCollected + $chequesCollected;

        $manualCreditGranted = UserCreditGrantService::sumManualGrantsInRange(
            $atelierId,
            $startString,
            $endString
        );

        $totalCreditGranted = $creditEarnedFromPurchases + $manualCreditGranted;
        // سود: فروش − تخفیف − بها − اعتبار وفاداری. اعتبار برگشت خرید هزینه نیست.
        $totalProfit = round($netSales - $discountGiven - $netPurchase - $creditCost, 2);

        return [
            'sales' => (float) $netSales,
            'profit' => (float) $totalProfit,
            'returns' => (float) $totalReturns,
            'gross_sales' => (float) round($totalSales, 2),
            'credit_earned_from_purchases' => (float) $creditEarnedFromPurchases,
            'manual_credit_granted' => (float) $manualCreditGranted,
            'total_credit_granted' => (float) $totalCreditGranted,
            'net_purchase' => (float) $netPurchase,
            'card_amount' => (float) round($cardAmount, 2),
            'cash_amount' => (float) round($cashAmount, 2),
            'cash_and_card_total' => (float) $cashAndCardTotal,
            'installments_collected' => (float) $installmentsCollected,
            'debts_collected' => (float) $debtsCollected,
            'cheques_collected' => (float) $chequesCollected,
            'cheque_payments' => (float) round($chequePayments, 2),
            'total_collected' => (float) round($totalCollected, 2),
            'uncollected_installments' => (float) $uncollectedFromPeriodSales,
            'uncollected_period_debts' => (float) round($uncollectedPeriodDebts, 2),
            'uncollected_debts' => (float) round($openDebts, 2),
            'uncollected_cheques' => (float) round($openCheques, 2),
            'open_debt' => (float) round($openDebts, 2),
            'open_cheques' => (float) round($openCheques, 2),
            'credit_used_total' => (float) round($creditUsedTotal, 2),
            'settlement_total' => (float) $settlementTotal,
            'discount_given' => (float) round($discountGiven, 2),
        ];
    }

    /**
     * تخفیف داده‌شده روی یک فاکتور (مبلغ ثبت‌شده یا اختلاف جمع خطوط با مبلغ نهایی فاکتور).
     */
    public static function discountGivenForPurchase(Purchase $purchase): float
    {
        if (Schema::hasColumn('purchases', 'discount_amount')
            && (float) $purchase->discount_amount > 0) {
            return (float) $purchase->discount_amount;
        }

        $lineTotal = PurchaseSaleSnapshot::originalSales($purchase);
        if ($lineTotal <= 0) {
            return 0.0;
        }

        if ($purchase->isInstallment()) {
            return 0.0;
        }

        // جمع خطوط اصلی − مبلغ فاکتور = تخفیف (اعتبار مصرف‌شده جداگانه ثبت می‌شود)
        $stored = (float) $purchase->total_amount;
        if ($stored <= 0.009) {
            $stored = $lineTotal;
        }

        return max(0, round($lineTotal - $stored, 2));
    }

    /**
     * خلاصهٔ حساب‌های روز برای تطبیق (فروش، نقد، کارت، اقساط، جمع وصول، تخفیف).
     *
     * @param  array<string, float>  $metrics
     * @return array<string, float>
     */
    public static function accountsBreakdown(array $metrics): array
    {
        return [
            'total_sales' => (float) ($metrics['sales'] ?? 0),
            'gross_sales' => (float) ($metrics['gross_sales'] ?? $metrics['sales'] ?? 0),
            'total_returns' => (float) ($metrics['returns'] ?? 0),
            'cash_amount' => (float) ($metrics['cash_amount'] ?? 0),
            'card_amount' => (float) ($metrics['card_amount'] ?? 0),
            'installments_collected' => (float) ($metrics['installments_collected'] ?? 0),
            'debts_collected' => (float) ($metrics['debts_collected'] ?? 0),
            'cheques_collected' => (float) ($metrics['cheques_collected'] ?? 0),
            'cheque_payments' => (float) ($metrics['cheque_payments'] ?? 0),
            'total_collected' => (float) ($metrics['total_collected'] ?? 0),
            'discount_given' => (float) ($metrics['discount_given'] ?? 0),
            'credit_used_total' => (float) ($metrics['credit_used_total'] ?? 0),
            'settlement_total' => (float) ($metrics['settlement_total'] ?? 0),
            'uncollected_installments' => (float) ($metrics['uncollected_installments'] ?? 0),
            'uncollected_debts' => (float) ($metrics['uncollected_debts'] ?? 0),
            'uncollected_cheques' => (float) ($metrics['uncollected_cheques'] ?? 0),
            'open_debt' => (float) ($metrics['open_debt'] ?? $metrics['uncollected_debts'] ?? 0),
            'open_cheques' => (float) ($metrics['open_cheques'] ?? $metrics['uncollected_cheques'] ?? 0),
        ];
    }

    /**
     * نقد/کارت قابل‌قبول برای فاکتور (با سقف بر اساس اقلام باقی‌مانده).
     *
     * @return array{0: float, 1: float}
     */
    public static function settlementForPurchase(Purchase $purchase, float $lineSales): array
    {
        $snapshot = PurchaseSaleSnapshot::forPurchase($purchase);
        $card = (float) $snapshot['original_card'];
        $cash = (float) $snapshot['original_cash'];

        if ($purchase->isInstallment()) {
            return [$card, $cash];
        }

        if ($purchase->isDebt()) {
            return [0.0, 0.0];
        }

        if ($purchase->isCheque()) {
            // بخش نقد/کارت فروش ترکیبی در وصول همان روز حساب می‌شود
            return [$card, $cash];
        }

        $payable = max(0, round(
            $lineSales - (float) $purchase->discount_amount - (float) $snapshot['original_credit_used'],
            2
        ));
        $settlement = $card + $cash;

        if ($settlement > $payable + 0.02 && $settlement > 0) {
            $ratio = $payable / $settlement;
            $card = round($card * $ratio, 2);
            $cash = round($cash * $ratio, 2);
            $fix = round($payable - ($card + $cash), 2);
            if (abs($fix) >= 0.01) {
                $cash = round($cash + $fix, 2);
            }
        }

        return [$card, $cash];
    }

    public static function installmentsCollectedInRange(int $atelierId, string $start, string $end): float
    {
        return (float) Installment::query()
            ->where('is_paid', true)
            ->where('installment_number', '>', 1)
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$start, $end])
            ->whereHas('purchase', function ($q) use ($atelierId) {
                $q->forAtelier($atelierId);
            })
            ->sum('amount');
    }

    public static function debtsCollectedInRange(int $atelierId, string $start, string $end): float
    {
        if (! Schema::hasColumn('purchases', 'is_debt_settled')) {
            return 0.0;
        }

        $payments = collect();
        if (Schema::hasTable('purchase_debt_payments')) {
            $payments = PurchaseDebtPayment::query()
                ->whereBetween('paid_at', [$start, $end])
                ->whereHas('purchase', function ($q) use ($atelierId) {
                    $q->forAtelier($atelierId)->where('payment_type', 'debt');
                })
                ->get();
        }

        $legacyQuery = Purchase::query()
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('is_debt_settled', true)
            ->whereNotNull('debt_settled_at')
            ->whereBetween('debt_settled_at', [$start, $end]);

        if (Schema::hasTable('purchase_debt_payments')) {
            $legacyQuery->whereDoesntHave('debtPayments');
        }

        $legacy = $legacyQuery->get();

        $purchaseIds = $payments->pluck('purchase_id')
            ->merge($legacy->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $nets = self::netDebtCollectionAmounts($purchaseIds);

        $fromPayments = 0.0;
        foreach ($payments as $payment) {
            $fromPayments += $nets['payments'][(int) $payment->id]
                ?? round((float) $payment->card_amount + (float) $payment->cash_amount, 2);
        }

        $legacyTotal = 0.0;
        foreach ($legacy as $purchase) {
            $legacyTotal += $nets['legacy'][(int) $purchase->id]
                ?? round((float) $purchase->debt_settled_card_amount + (float) $purchase->debt_settled_cash_amount, 2);
        }

        return round($fromPayments + $legacyTotal, 2);
    }

    /**
     * نقد و کارتی که از فاکتور نسیه به مشتری برگشت شده.
     *
     * @param  array<int>  $purchaseIds
     * @return array<int, float>
     */
    public static function debtRefundedCashCardByPurchase(array $purchaseIds): array
    {
        $purchaseIds = array_values(array_unique(array_filter(array_map('intval', $purchaseIds))));
        if ($purchaseIds === []
            || ! Schema::hasTable('purchase_item_returns')
            || ! Schema::hasColumn('purchase_item_returns', 'cash_refunded')
        ) {
            return [];
        }

        return PurchaseItemReturn::query()
            ->whereIn('purchase_id', $purchaseIds)
            ->selectRaw('purchase_id, SUM(COALESCE(cash_refunded, 0) + COALESCE(card_refunded, 0)) as refunded')
            ->groupBy('purchase_id')
            ->pluck('refunded', 'purchase_id')
            ->mapWithKeys(fn ($amount, $purchaseId) => [(int) $purchaseId => (float) $amount])
            ->all();
    }

    /**
     * ماندهٔ هر پرداخت نسیه بعد از برگشت. برگشت از قدیمی‌ترین پرداخت کم می‌شود
     * تا وصولِ برگشت‌خورده در جمع وصول و اختلاف روز نماند.
     *
     * @param  array<int>  $purchaseIds
     * @return array{payments: array<int, float>, legacy: array<int, float>}
     */
    public static function netDebtCollectionAmounts(array $purchaseIds): array
    {
        $purchaseIds = array_values(array_unique(array_filter(array_map('intval', $purchaseIds))));
        $paymentNets = [];
        $legacyNets = [];
        if ($purchaseIds === []) {
            return ['payments' => $paymentNets, 'legacy' => $legacyNets];
        }

        $refundPool = self::debtRefundedCashCardByPurchase($purchaseIds);
        $purchasesWithPayments = [];

        if (Schema::hasTable('purchase_debt_payments')) {
            $allPayments = PurchaseDebtPayment::query()
                ->whereIn('purchase_id', $purchaseIds)
                ->orderBy('paid_at')
                ->orderBy('id')
                ->get();

            foreach ($allPayments as $payment) {
                $purchaseId = (int) $payment->purchase_id;
                $purchasesWithPayments[$purchaseId] = true;
                $amount = round((float) $payment->card_amount + (float) $payment->cash_amount, 2);
                $cut = min($amount, max(0, (float) ($refundPool[$purchaseId] ?? 0)));
                $refundPool[$purchaseId] = round(((float) ($refundPool[$purchaseId] ?? 0)) - $cut, 2);
                $paymentNets[(int) $payment->id] = round($amount - $cut, 2);
            }
        }

        $legacyPurchases = Purchase::query()
            ->whereIn('id', $purchaseIds)
            ->where('payment_type', 'debt')
            ->get(['id', 'debt_settled_card_amount', 'debt_settled_cash_amount']);

        foreach ($legacyPurchases as $purchase) {
            $purchaseId = (int) $purchase->id;
            if (isset($purchasesWithPayments[$purchaseId])) {
                continue;
            }
            $amount = round((float) $purchase->debt_settled_card_amount + (float) $purchase->debt_settled_cash_amount, 2);
            $cut = min($amount, max(0, (float) ($refundPool[$purchaseId] ?? 0)));
            $legacyNets[$purchaseId] = round($amount - $cut, 2);
        }

        return ['payments' => $paymentNets, 'legacy' => $legacyNets];
    }

    /**
     * آیا چکِ متصل به فروش تا پایان بازه تسویه شده است؟
     * وصول بانکی یا ظهرنویسی (انتقال به بستانکار) هر دو طلب فروش را می‌بندند.
     */
    public static function isChequeClearedAsOf(Purchase $purchase, string $endString): bool
    {
        if (! $purchase->isCheque()) {
            return true;
        }

        $cheque = $purchase->cheque;
        if (! $cheque) {
            return false;
        }

        $status = $cheque->getRawOriginal('status');
        $end = Carbon::parse($endString);

        $clearedAt = $cheque->getRawOriginal('cleared_at');
        if ($status === \App\Models\Cheque::STATUS_CLEARED && $clearedAt
            && Carbon::parse($clearedAt)->lte($end)) {
            return true;
        }

        $transferredAt = $cheque->getRawOriginal('transferred_at');
        if ($status === \App\Models\Cheque::STATUS_TRANSFERRED && $transferredAt
            && Carbon::parse($transferredAt)->lte($end)) {
            return true;
        }

        return false;
    }

    /**
     * فروش‌های چکی قبل از بازه که داخل بازه وصول شده‌اند.
     * مبنای تعهدی دیگر این مبالغ را به سود دوره اضافه نمی‌کند (وصول = جابه‌جایی دارایی).
     *
     * @return array{0: float, 1: float} [sumSaleAmounts, sumCosts]
     */
    public static function priorChequeClearAmounts(int $atelierId, string $start, string $end): array
    {
        if (! Schema::hasTable('cheques') || ! Schema::hasColumn('purchases', 'cheque_id')) {
            return [0.0, 0.0];
        }

        $purchases = Purchase::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('payment_type', 'cheque')->orWhereNotNull('cheque_id');
            })
            ->where('created_at', '<', $start)
            ->whereHas('cheque', function ($q) use ($start, $end) {
                $q->where('status', \App\Models\Cheque::STATUS_CLEARED)
                    ->whereNotNull('cleared_at')
                    ->whereBetween('cleared_at', [$start, $end]);
            })
            ->with(['purchasedProducts', 'cheque'])
            ->get();

        $sales = 0.0;
        $costs = 0.0;
        foreach ($purchases as $purchase) {
            $saleAmount = PurchaseSaleSnapshot::originalSales($purchase);
            if ($saleAmount <= 0) {
                $saleAmount = $purchase->remainingLineSalesTotal();
            }
            $chequeAmount = $purchase->chequeAmount();
            if ($chequeAmount <= 0) {
                $chequeAmount = max(0, round($saleAmount - $purchase->immediatePaidAmount(), 2));
            }
            if ($saleAmount <= 0) {
                continue;
            }
            $chequeFraction = min(1, max(0, $chequeAmount / $saleAmount));
            $lineCost = $purchase->remainingLinePurchaseCost();

            // فقط بخش چکی: برگشت اثر منفی + بهای تمام‌شده همان سهم
            $sales += $chequeAmount;
            $costs += round($lineCost * $chequeFraction, 2);
        }

        return [round($sales, 2), round($costs, 2)];
    }

    /**
     * مبلغ چک‌های متصل به فروش که در بازه وصول بانکی یا ظهرنویسی شده‌اند.
     */
    public static function chequesCollectedInRange(int $atelierId, string $start, string $end): float
    {
        if (! Schema::hasTable('cheques') || ! Schema::hasColumn('purchases', 'cheque_id')) {
            return 0.0;
        }

        return (float) Purchase::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('payment_type', 'cheque')->orWhereNotNull('cheque_id');
            })
            ->whereNotNull('cheque_id')
            ->whereHas('cheque', function ($q) use ($start, $end) {
                $q->where(function ($inner) use ($start, $end) {
                    $inner->where(function ($c) use ($start, $end) {
                        // فقط وصول‌هایی که به صندوق رفته‌اند در انتظار واریز تطبیق‌اند؛
                        // وصول مستقیم به حساب بانکی/تنخواه از قبل در موجودی حساب نشسته.
                        $c->where('status', \App\Models\Cheque::STATUS_CLEARED)
                            ->whereNotNull('cleared_at')
                            ->whereBetween('cleared_at', [$start, $end])
                            ->where(function ($dest) {
                                $dest->whereNull('shop_account_id')
                                    ->orWhereHas('shopAccount', function ($account) {
                                        $account->where('type', \App\Models\ShopAccount::TYPE_TILL)
                                            ->orWhere('legacy_slot', \App\Models\ShopAccount::LEGACY_TILL);
                                    });
                            });
                    })->orWhere(function ($c) use ($start, $end) {
                        $c->where('status', \App\Models\Cheque::STATUS_TRANSFERRED)
                            ->whereNotNull('transferred_at')
                            ->whereBetween('transferred_at', [$start, $end]);
                    });
                });
            })
            ->with(['purchasedProducts', 'cheque'])
            ->get()
            ->sum(function (Purchase $purchase) {
                $chequeAmount = $purchase->chequeAmount();
                if ($chequeAmount > 0) {
                    return $chequeAmount;
                }
                $payable = $purchase->payableAmount();
                if ($payable > 0) {
                    return $payable;
                }
                if ($purchase->remainingLineSalesTotal() <= 0.02) {
                    return 0.0;
                }

                return PurchaseSaleSnapshot::originalSales($purchase);
            });
    }

    public static function totalUncollectedDebts(int $atelierId): float
    {
        return self::openDebtsAsOf($atelierId, Carbon::now('Asia/Tehran'));
    }

    public static function totalUncollectedCheques(int $atelierId): float
    {
        return self::openChequeSalesAsOf($atelierId, Carbon::now('Asia/Tehran'));
    }

    /**
     * مجموع فروش‌های چکی وصول‌نشده تا پایان یک روز (اثر منفی روی موجودی حساب).
     * چک ظهرنویسی‌شده دیگر باز نیست (طلب فروش با انتقال بسته شده).
     */
    public static function openChequeSalesAsOf(int $atelierId, Carbon $asOfDate): float
    {
        if (! Schema::hasTable('cheques') || ! Schema::hasColumn('purchases', 'cheque_id')) {
            return 0.0;
        }

        $endString = $asOfDate->copy()->setTimezone('Asia/Tehran')->endOfDay()->format('Y-m-d H:i:s');

        return (float) Purchase::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('payment_type', 'cheque')
                    ->orWhereNotNull('cheque_id');
            })
            ->where('total_amount', '>', 0)
            ->where('created_at', '<=', $endString)
            ->where(function ($q) use ($endString) {
                $q->whereHas('cheque', function ($cq) use ($endString) {
                    // هنوز نه پاس شده و نه ظهرنویسی شده تا پایان بازه
                    $cq->where(function ($notCleared) use ($endString) {
                        $notCleared->where('status', '!=', \App\Models\Cheque::STATUS_CLEARED)
                            ->orWhereNull('cleared_at')
                            ->orWhere('cleared_at', '>', $endString);
                    })->where(function ($notTransferred) use ($endString) {
                        $notTransferred->where('status', '!=', \App\Models\Cheque::STATUS_TRANSFERRED)
                            ->orWhereNull('transferred_at')
                            ->orWhere('transferred_at', '>', $endString);
                    });
                })->orWhereDoesntHave('cheque');
            })
            ->with(['purchasedProducts', 'cheque'])
            ->get()
            ->sum(function (Purchase $purchase) {
                $chequeAmount = $purchase->chequeAmount();
                if ($chequeAmount > 0) {
                    return $chequeAmount;
                }
                $payable = $purchase->payableAmount();
                if ($payable > 0) {
                    return $payable;
                }
                if ($purchase->remainingLineSalesTotal() <= 0.02) {
                    return 0.0;
                }

                return PurchaseSaleSnapshot::originalSales($purchase);
            });
    }

    /**
     * مجموع بدهی‌های قرضی باز تا پایان یک روز.
     */
    public static function openDebtsAsOf(int $atelierId, Carbon $asOfDate): float
    {
        if (! Schema::hasColumn('purchases', 'is_debt_settled')) {
            return 0.0;
        }

        $endString = $asOfDate->copy()->setTimezone('Asia/Tehran')->endOfDay()->format('Y-m-d H:i:s');

        return (float) Purchase::query()
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('total_amount', '>', 0)
            ->where('created_at', '<=', $endString)
            ->where(function ($q) use ($endString) {
                $q->where('is_debt_settled', false)
                    ->orWhere(function ($q2) use ($endString) {
                        $q2->where('is_debt_settled', true)
                            ->whereNotNull('debt_settled_at')
                            ->where('debt_settled_at', '>', $endString);
                    });
            })
            ->with(array_filter([
                'purchasedProducts',
                Schema::hasTable('purchase_debt_payments') ? 'debtPayments' : null,
            ]))
            ->get()
            ->sum(function (Purchase $purchase) use ($endString) {
                return $purchase->outstandingDebtAmount($endString);
            });
    }

    public static function totalUncollectedInstallments(int $atelierId): float
    {
        return (float) Installment::query()
            ->where('is_paid', false)
            ->whereHas('purchase', function ($q) use ($atelierId) {
                $q->forAtelier($atelierId)->where('payment_type', 'installment');
            })
            ->sum('amount');
    }

    public static function salesAndProfitForDate(int $atelierId, Carbon $dateTehran): array
    {
        $day = $dateTehran->copy()->setTimezone('Asia/Tehran');
        $start = $day->copy()->startOfDay();
        $end = $day->copy()->endOfDay();

        return self::salesAndProfitForRange($atelierId, $start, $end);
    }

    /**
     * فروش و سود به تفکیک روز — همان فرمول گزارش فروش، با یک بار خواندن فاکتورها.
     *
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     from_date_jalali: string,
     *     to_date_jalali: string,
     *     total_sales: float,
     *     total_profit: float,
     *     daily: array<int, array<string, mixed>>
     * }
     */
    public static function salesAndProfitByDay(int $atelierId, Carbon $startDate, Carbon $endDate): array
    {
        $start = $startDate->copy()->setTimezone('Asia/Tehran')->startOfDay();
        $end = $endDate->copy()->setTimezone('Asia/Tehran')->endOfDay();
        $startString = $start->format('Y-m-d H:i:s');
        $endString = $end->format('Y-m-d H:i:s');
        $dayCount = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        $weekdays = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
        $buckets = [];
        for ($i = 0; $i < $dayCount; $i++) {
            $day = $start->copy()->addDays($i);
            $key = $day->format('Y-m-d');
            $jalali = Jalalian::fromCarbon($day);
            $buckets[$key] = [
                'date' => $key,
                'date_jalali' => $jalali->format('Y-m-d'),
                'weekday' => $weekdays[$jalali->getDayOfWeek()] ?? '',
                'sales' => 0.0,
                'gross_sales' => 0.0,
                'returns' => 0.0,
                'discount_given' => 0.0,
                'net_purchase' => 0.0,
                'credit_cost' => 0.0,
                'profit' => 0.0,
                'purchases_count' => 0,
            ];
        }

        $with = ['purchasedProducts'];
        if (Schema::hasTable('purchase_item_returns')) {
            $with[] = 'itemReturns';
        }
        $purchasesQuery = Purchase::with($with)
            ->forAtelier($atelierId);

        if ($start->toDateString() === $end->toDateString()) {
            $purchasesQuery->whereDate('created_at', $start->toDateString());
        } else {
            $purchasesQuery->whereBetween('created_at', [$startString, $endString]);
        }

        foreach ($purchasesQuery->get() as $purchase) {
            $invoiceSales = self::invoiceSalesAmount($purchase);
            if ($invoiceSales <= 0) {
                continue;
            }

            $rawCreated = $purchase->getRawOriginal('created_at');
            $key = Carbon::parse($rawCreated)->setTimezone('Asia/Tehran')->format('Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }

            $snapshot = PurchaseSaleSnapshot::forPurchase($purchase);
            $saleAmount = (float) $snapshot['original_sales'];
            $used = (float) $snapshot['original_credit_used'];
            $funded = CustomerCreditExpenseService::returnFundedForPurchase($atelierId, (int) $purchase->id);

            $buckets[$key]['gross_sales'] += $saleAmount;
            $buckets[$key]['discount_given'] += self::discountGivenForPurchase($purchase);
            $buckets[$key]['net_purchase'] += (float) $snapshot['original_cost'];
            $buckets[$key]['credit_cost'] += CustomerCreditExpenseService::loyaltyPortion($used, $funded);
            $buckets[$key]['purchases_count']++;
        }

        if (Schema::hasTable('purchase_item_returns')) {
            $dayReturns = PurchaseItemReturn::query()
                ->forAtelier($atelierId)
                ->whereBetween('created_at', [$startString, $endString])
                ->get(['return_sale_total', 'return_purchase_total', 'created_at']);
            foreach ($dayReturns as $returned) {
                $raw = $returned->getRawOriginal('created_at');
                $key = Carbon::parse($raw)->setTimezone('Asia/Tehran')->format('Y-m-d');
                if (! isset($buckets[$key])) {
                    continue;
                }
                $buckets[$key]['returns'] += (float) $returned->return_sale_total;
                $buckets[$key]['net_purchase'] -= (float) $returned->return_purchase_total;
            }
        }

        $daily = [];
        $totalSales = 0.0;
        $totalProfit = 0.0;
        $totalGross = 0.0;
        $totalReturns = 0.0;
        foreach ($buckets as $row) {
            $gross = round((float) $row['gross_sales'], 2);
            $returns = round((float) $row['returns'], 2);
            $sales = round($gross - $returns, 2);
            $profit = round(
                $sales - (float) $row['discount_given'] - (float) $row['net_purchase'] - (float) $row['credit_cost'],
                2
            );
            $daily[] = [
                'date' => $row['date'],
                'date_jalali' => $row['date_jalali'],
                'weekday' => $row['weekday'],
                'gross_sales' => $gross,
                'returns' => $returns,
                'sales' => $sales,
                'profit' => $profit,
                'purchases_count' => (int) $row['purchases_count'],
            ];
            $totalSales += $sales;
            $totalProfit += $profit;
            $totalGross += $gross;
            $totalReturns += $returns;
        }

        return [
            'from_date' => $start->format('Y-m-d'),
            'to_date' => $end->format('Y-m-d'),
            'from_date_jalali' => Jalalian::fromCarbon($start)->format('Y-m-d'),
            'to_date_jalali' => Jalalian::fromCarbon($end)->format('Y-m-d'),
            'total_sales' => round($totalSales, 2),
            'total_gross_sales' => round($totalGross, 2),
            'total_returns' => round($totalReturns, 2),
            'total_profit' => round($totalProfit, 2),
            'daily' => $daily,
        ];
    }

    /**
     * سود خالص قابل تقسیم شرکا — همان فرمول گزارش سود و ضرر فروشگاه:
     * سود ناخالص فروش منهای هزینه‌های جاری و سند خرید دستی.
     *
     * @return array{sales: float, gross_profit: float, operating_expense: float, manual_purchases: float, total_expenses: float, net_profit: float}
     */
    public static function posNetProfitForRange(int $atelierId, Carbon $startDate, Carbon $endDate): array
    {
        $metrics = self::salesAndProfitForRange($atelierId, $startDate, $endDate);
        $from = $startDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d');
        $to = $endDate->copy()->setTimezone('Asia/Tehran')->format('Y-m-d');

        $expenseBase = Expense::where('atelier_id', $atelierId)
            ->where('type', 'جاری')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to);

        $operatingExpenses = (float) CustomerCreditExpenseService::excludeFromTotals(clone $expenseBase)->sum('amount');
        $manualPurchases = ManualTrade::sumAmount($atelierId, ManualTrade::TYPE_PURCHASE, $from, $to);
        $totalExpenses = $operatingExpenses + $manualPurchases;
        $grossProfit = (float) ($metrics['profit'] ?? 0);

        return [
            'sales' => round((float) ($metrics['sales'] ?? 0), 2),
            'gross_profit' => round($grossProfit, 2),
            'operating_expense' => round($operatingExpenses, 2),
            'manual_purchases' => round($manualPurchases, 2),
            'total_expenses' => round($totalExpenses, 2),
            'net_profit' => round($grossProfit - $totalExpenses, 2),
        ];
    }

    /**
     * مبلغ فروش قابل‌اتکای یک فاکتور: اقلام خط، وگرنه total_amount، وگرنه نقد+کارت.
     */
    public static function invoiceSalesAmount(\App\Models\Purchase $purchase): float
    {
        $original = PurchaseSaleSnapshot::originalSales($purchase);
        if ($original > 0) {
            return $original;
        }

        $total = (float) $purchase->total_amount;
        if ($total > 0) {
            return round($total, 2);
        }

        return round((float) $purchase->card_amount + (float) $purchase->cash_amount, 2);
    }

    /**
     * اثر برگشت‌های بازه: مبلغ و بها در روز برگشت؛ برگشت کارتخوان روی روز فروش.
     *
     * @return array{sales: float, cost: float, cash_refunded: float, pos_refunded: float}
     */
    public static function returnsImpactInRange(
        int $atelierId,
        string $startString,
        string $endString,
        string $startDay,
        string $endDay
    ): array {
        $empty = ['sales' => 0.0, 'cost' => 0.0, 'cash_refunded' => 0.0, 'pos_refunded' => 0.0];
        if (! Schema::hasTable('purchase_item_returns')) {
            return $empty;
        }

        $sales = 0.0;
        $cost = 0.0;
        $cashRefunded = 0.0;
        $rows = PurchaseItemReturn::query()
            ->forAtelier($atelierId)
            ->whereBetween('created_at', [$startString, $endString])
            ->get();
        foreach ($rows as $row) {
            $sales += (float) $row->return_sale_total;
            $cost += (float) $row->return_purchase_total;
            $cashRefunded += (float) ($row->cash_refunded ?? 0);
        }

        $posRefunded = 0.0;
        if (Schema::hasColumn('purchase_item_returns', 'card_refund_destination')) {
            $posRows = PurchaseItemReturn::query()
                ->forAtelier($atelierId)
                ->where('card_refund_destination', PurchaseItemReturnService::CARD_REFUND_POS_TERMINAL)
                ->whereHas('purchase', function ($q) use ($atelierId, $startDay, $endDay, $startString, $endString) {
                    $q->forAtelier($atelierId);
                    if ($startDay === $endDay) {
                        $q->whereDate('created_at', $startDay);
                    } else {
                        $q->whereBetween('created_at', [$startString, $endString]);
                    }
                })
                ->get(['card_refunded']);
            foreach ($posRows as $row) {
                $posRefunded += (float) ($row->card_refunded ?? 0);
            }
        }

        return [
            'sales' => round($sales, 2),
            'cost' => round($cost, 2),
            'cash_refunded' => round($cashRefunded, 2),
            'pos_refunded' => round($posRefunded, 2),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\ReturnedProduct>  $returnedProducts
     * @return array{0: float, 1: float}
     */
    public static function sumReturnedProducts($returnedProducts): array
    {
        $totalReturns = 0.0;
        $totalReturnsPurchase = 0.0;

        foreach ($returnedProducts as $returned) {
            $totalReturns += (float) $returned->sale_price;
            $totalReturnsPurchase += $returned->product
                ? (float) $returned->product->purchase_price
                : 0.0;
        }

        return [$totalReturns, $totalReturnsPurchase];
    }
}
