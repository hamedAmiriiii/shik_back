<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\ManualTrade;
use App\Models\Purchase;
use App\Services\CustomerCreditExpenseService;
use App\Services\DocumentPaymentService;
use App\Services\ShopAccountBalanceService;
use App\Services\ShopSalesReportService;
use App\Services\AccountingPeriodCloseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use Carbon\Carbon;

class FinancialReportController extends Controller
{
    /**
     * گزارش مالی ماهانه
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function monthlyReport(Request $request)
    {
        try {
            $atelierId = $this->shopAtelierIdOrAbort($request);
            CustomerCreditExpenseService::alignLoyaltyExpenses($atelierId);
            DocumentPaymentService::repairUncoveredInvoiceSplits((int) $atelierId);

            // دریافت محدوده تاریخ (اختیاری)
            $startDate = $request->input('start_date'); // فرمت: YYYY-MM-DD (شمسی)
            $endDate = $request->input('end_date'); // فرمت: YYYY-MM-DD (شمسی)

            // تبدیل تاریخ‌های شمسی به میلادی برای کوئری
            $startCarbon = null;
            $endCarbon = null;

            if ($startDate) {
                try {
                    $startCarbon = Jalalian::fromFormat('Y-m-d', $startDate)->toCarbon();
                } catch (\Exception $e) {
                    return response([
                        'errorText' => 'فرمت تاریخ شروع نامعتبر است. فرمت صحیح: YYYY-MM-DD (شمسی)',
                        'hasError' => true,
                        'statusCode' => 400
                    ], 400);
                }
            }

            if ($endDate) {
                try {
                    $endCarbon = Jalalian::fromFormat('Y-m-d', $endDate)->toCarbon();
                } catch (\Exception $e) {
                    return response([
                        'errorText' => 'فرمت تاریخ پایان نامعتبر است. فرمت صحیح: YYYY-MM-DD (شمسی)',
                        'hasError' => true,
                        'statusCode' => 400
                    ], 400);
                }
            }

            $period = (string) $request->input('period', 'current');
            if (! in_array($period, ['current', 'all'], true)) {
                $period = 'current';
            }
            $periodMeta = AccountingPeriodCloseService::openPeriodMeta($atelierId);
            $explicitRange = (bool) ($startDate || $endDate);

            // اگر تاریخ شروع مشخص نشده، اولین تاریخی که داده داریم را پیدا می‌کنیم
            if (!$startCarbon) {
                if (! $explicitRange && $period === 'current') {
                    $openStart = AccountingPeriodCloseService::openPeriodStartGregorian($atelierId);
                    if ($openStart) {
                        $startCarbon = $openStart;
                    }
                }
            }

            if (!$startCarbon) {
                $firstPurchaseDate = Purchase::forAtelier($atelierId)->min('created_at');
                $firstExpenseDate = Expense::where('atelier_id', $atelierId)->min('date');
                $firstInvoiceDate = Invoice::where('atelier_id', $atelierId)->min('date');
                $firstIncomeDate = Income::where('atelier_id', $atelierId)->min('date');
                $firstTradeDate = ManualTrade::tableReady()
                    ? ManualTrade::where('atelier_id', $atelierId)->min('date')
                    : null;
                
                // تبدیل تاریخ‌های expense و invoice به Carbon (اگر وجود داشته باشند)
                $dates = [];
                if ($firstPurchaseDate) {
                    $dates[] = Carbon::parse($firstPurchaseDate);
                }
                if ($firstExpenseDate) {
                    $dates[] = Carbon::parse($firstExpenseDate);
                }
                if ($firstInvoiceDate) {
                    $dates[] = Carbon::parse($firstInvoiceDate);
                }
                if ($firstIncomeDate) {
                    $dates[] = Carbon::parse($firstIncomeDate);
                }
                if ($firstTradeDate) {
                    $dates[] = Carbon::parse($firstTradeDate);
                }
                
                // اگر داده‌ای وجود داشت، از اولین تاریخ شروع می‌کنیم
                if (!empty($dates)) {
                    $startCarbon = min($dates);
                } else {
                    // اگر هیچ داده‌ای وجود نداشت، از ابتدای سال 1400 شمسی شروع می‌کنیم
                    try {
                        $startCarbon = (new Jalalian(1400, 1, 1, 0, 0, 0))->toCarbon();
                    } catch (\Exception $e) {
                        // اگر خطا در تبدیل تاریخ رخ داد، از ابتدای سال جاری میلادی شروع کن
                        $startCarbon = Carbon::now()->startOfYear();
                    }
                }
            }

            // اگر تاریخ پایان مشخص نشده، تا الان
            if (!$endCarbon) {
                $endCarbon = Carbon::now();
            }

            // تبدیل به ابتدا و انتهای روز
            $startCarbon = $startCarbon->startOfDay();
            $endCarbon = $endCarbon->endOfDay();

        // دریافت تمام ماه‌های موجود در بازه زمانی
        $months = $this->getMonthsInRange($startCarbon, $endCarbon);

        $monthlyData = [];
        $totals = [
            'total_sales' => 0,
            'total_gross_sales' => 0,
            'total_returns' => 0,
            'total_purchases' => 0,
            'total_profit' => 0,
            'total_expenses' => 0,
            'total_incomes' => 0,
            'total_invoices' => 0,
            'total_manual_purchases' => 0,
            'total_manual_sales' => 0,
            'total_net_profit' => 0,
            'total_account_balance' => 0,
            'total_credit_granted' => 0,
            'card_amount' => 0,
            'cash_amount' => 0,
            'cash_and_card_total' => 0,
            'installments_collected' => 0,
            'total_collected' => 0,
            'uncollected_installments' => 0,
            'uncollected_debts' => 0,
            'open_cheques' => 0,
            'cheques_collected' => 0,
            'credit_used_total' => 0,
            'invoice_cash_out' => 0,
            'invoice_unpaid' => 0,
            'invoice_vat' => 0,
            'invoice_discount' => 0,
            'invoice_payable' => 0,
            'invoice_settled' => 0,
            'invoice_pending_cheque' => 0,
            'invoice_open_credit' => 0,
            'invoice_uncovered' => 0,
            'invoice_overpaid' => 0,
            'expense_cash_out' => 0,
        ];

        foreach ($months as $month) {
            $monthData = $this->calculateMonthData(
                $month['start'],
                $month['end'],
                $month['year'],
                $month['month'],
                $atelierId
            );
            
            $monthlyData[] = $monthData;

            // اضافه کردن به مجموع
            $totals['total_sales'] += $monthData['total_sales'];
            $totals['total_gross_sales'] += $monthData['total_gross_sales'] ?? $monthData['total_sales'];
            $totals['total_returns'] += $monthData['total_returns'] ?? 0;
            $totals['total_purchases'] += $monthData['total_purchases'];
            $totals['total_profit'] += $monthData['total_profit'];
            $totals['total_expenses'] += $monthData['total_expenses'];
            $totals['total_incomes'] += $monthData['total_incomes'];
            $totals['total_invoices'] += $monthData['total_invoices'];
            $totals['total_manual_purchases'] += $monthData['total_manual_purchases'];
            $totals['total_manual_sales'] += $monthData['total_manual_sales'];
            $totals['total_net_profit'] += $monthData['net_profit'];
            $totals['total_account_balance'] += $monthData['account_balance'];
            $totals['total_credit_granted'] += $monthData['total_credit_granted'];
            $totals['card_amount'] += $monthData['card_amount'];
            $totals['cash_amount'] += $monthData['cash_amount'];
            $totals['cash_and_card_total'] += $monthData['cash_and_card_total'];
            $totals['installments_collected'] += $monthData['installments_collected'];
            $totals['total_collected'] += $monthData['total_collected'];
            $totals['uncollected_installments'] += $monthData['uncollected_installments'];
            $totals['open_cheques'] += $monthData['open_cheques'];
            $totals['cheques_collected'] += $monthData['cheques_collected'];
            $totals['credit_used_total'] += $monthData['credit_used_total'];
            $totals['uncollected_debts'] += $monthData['uncollected_debts'];
            $totals['invoice_cash_out'] += $monthData['invoice_cash_out'];
            $totals['invoice_unpaid'] += $monthData['invoice_unpaid'];
            $totals['invoice_vat'] += $monthData['invoice_vat'];
            $totals['invoice_discount'] += $monthData['invoice_discount'];
            $totals['invoice_payable'] += $monthData['invoice_payable'];
            $totals['invoice_settled'] += $monthData['invoice_settled'];
            $totals['invoice_pending_cheque'] += $monthData['invoice_pending_cheque'];
            $totals['invoice_open_credit'] += $monthData['invoice_open_credit'];
            $totals['invoice_uncovered'] += $monthData['invoice_uncovered'];
            $totals['invoice_overpaid'] += $monthData['invoice_overpaid'];
            $totals['expense_cash_out'] += $monthData['expense_cash_out'];
        }

            foreach ([
                'invoice_vat',
                'invoice_discount',
                'invoice_payable',
                'invoice_settled',
                'invoice_pending_cheque',
                'invoice_open_credit',
                'invoice_uncovered',
                'invoice_overpaid',
            ] as $coverageKey) {
                $totals[$coverageKey] = round((float) $totals[$coverageKey], 2);
            }

            $totals['reconstructed_account_balance'] = round((float) $totals['total_account_balance'], 2);
            $totals['total_account_balance'] = ShopAccountBalanceService::listedShopCashTotal($atelierId);

            $periodMeta['scope'] = $explicitRange ? 'custom' : $period;
            $periodMeta['applied_start'] = Jalalian::fromCarbon($startCarbon)->format('Y-m-d');
            $periodMeta['applied_end'] = Jalalian::fromCarbon($endCarbon)->format('Y-m-d');

            return response([
                'meta' => [
                    'atelier_id' => $atelierId,
                    'total_uncollected_installments' => ShopSalesReportService::totalUncollectedInstallments($atelierId),
                    'period' => $periodMeta,
                ],
                'data' => $monthlyData,
                'totals' => $totals,
            ], 200);
        } catch (\Exception $e) {
            return response([
                'errorText' => $e->getMessage(),
                'hasError' => true,
                'statusCode' => 500,
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * دریافت لیست ماه‌ها در بازه زمانی
     */
    private function getMonthsInRange(Carbon $start, Carbon $end): array
    {
        $months = [];
        
        // بررسی معتبر بودن تاریخ شروع و پایان
        $minCarbon = Carbon::create(1621, 1, 1); // سال 1000 شمسی
        $maxCarbon = Carbon::create(2221, 12, 31); // سال 3000 شمسی
        
        // اگر تاریخ شروع خیلی قدیمی است، از ابتدای سال 1400 شمسی شروع کن
        if ($start->lt($minCarbon)) {
            try {
                $start = (new Jalalian(1400, 1, 1, 0, 0, 0))->toCarbon();
            } catch (\Exception $e) {
                $start = Carbon::now()->startOfYear();
            }
        }
        
        // اگر تاریخ پایان خیلی جدید است، تا الان محدود کن
        if ($end->gt($maxCarbon)) {
            $end = Carbon::now();
        }
        
        // اگر تاریخ شروع بعد از تاریخ پایان است، آرایه خالی برگردان
        if ($start->gt($end)) {
            return [];
        }
        
        $current = $start->copy();
        $processedMonths = []; // برای جلوگیری از تکرار
        $maxIterations = 500; // جلوگیری از حلقه بی‌نهایت
        $iteration = 0;

        while ($current->lte($end) && $iteration < $maxIterations) {
            $iteration++;
            
            // تبدیل به شمسی با بررسی معتبر بودن
            try {
                // بررسی اینکه تاریخ معتبر است یا نه (باید بعد از سال 1000 شمسی باشد)
                if ($current->lt($minCarbon)) {
                    // اگر تاریخ خیلی قدیمی است، به ماه بعد برو
                    $current = $current->copy()->addMonth()->startOfMonth();
                    continue;
                }
                
                $jalali = Jalalian::fromCarbon($current);
                $year = $jalali->getYear();
                $month = $jalali->getMonth();
                
                // بررسی معتبر بودن سال (باید بین 1000 تا 3000 باشد)
                if ($year < 1000 || $year > 3000) {
                    // اگر سال معتبر نیست، به ماه بعد برو
                    $current = $current->copy()->addMonth()->startOfMonth();
                    continue;
                }
            } catch (\Exception $e) {
                // اگر خطا در تبدیل تاریخ رخ داد، به ماه بعد برو
                $current = $current->copy()->addMonth()->startOfMonth();
                continue;
            }

            // بررسی اینکه این ماه قبلاً پردازش شده یا نه
            $monthKey = $year . '-' . $month;
            if (isset($processedMonths[$monthKey])) {
                // رفتن به ماه بعد
                $nextMonth = $month + 1;
                $nextYear = $year;
                if ($nextMonth > 12) {
                    $nextMonth = 1;
                    $nextYear++;
                }
                try {
                    $current = (new Jalalian($nextYear, $nextMonth, 1, 0, 0, 0))->toCarbon();
                } catch (\Exception $e) {
                    break; // اگر خطا در تبدیل تاریخ رخ داد، حلقه را متوقف کن
                }
                continue;
            }

            $processedMonths[$monthKey] = true;

            // ابتدا و انتهای ماه شمسی
            try {
                $monthStartJalali = new Jalalian($year, $month, 1, 0, 0, 0);
                $monthStart = $monthStartJalali->toCarbon();
                
                // تعداد روزهای ماه شمسی
                $daysInMonth = $monthStartJalali->getMonthDays();
                $monthEndJalali = new Jalalian($year, $month, $daysInMonth, 23, 59, 59);
                $monthEnd = $monthEndJalali->toCarbon();
            } catch (\Exception $e) {
                // اگر خطا در تبدیل تاریخ رخ داد، از تاریخ فعلی استفاده کن
                $monthStart = $current->copy()->startOfMonth();
                $monthEnd = $current->copy()->endOfMonth();
            }

            // محدود کردن به بازه درخواستی
            if ($monthStart->lt($start)) {
                $monthStart = $start->copy();
            }
            if ($monthEnd->gt($end)) {
                $monthEnd = $end->copy();
            }

            $months[] = [
                'year' => $year,
                'month' => $month,
                'start' => $monthStart,
                'end' => $monthEnd,
                'month_name' => $this->getMonthName($month),
            ];

            // رفتن به ماه بعد (اول ماه بعد)
            $nextMonth = $month + 1;
            $nextYear = $year;
            if ($nextMonth > 12) {
                $nextMonth = 1;
                $nextYear++;
            }
            try {
                $current = (new Jalalian($nextYear, $nextMonth, 1, 0, 0, 0))->toCarbon();
            } catch (\Exception $e) {
                break; // اگر خطا در تبدیل تاریخ رخ داد، حلقه را متوقف کن
            }
        }

        return $months;
    }

    /**
     * محاسبه داده‌های یک ماه
     */
    private function calculateMonthData(Carbon $start, Carbon $end, int $year, int $month, int $atelierId): array
    {
        $metrics = ShopSalesReportService::salesAndProfitForRange($atelierId, $start, $end);
        $netSales = $metrics['sales'];
        $grossSales = $metrics['gross_sales'] ?? $netSales;
        $totalReturns = $metrics['returns'] ?? 0;
        $netPurchase = $metrics['net_purchase'];
        $totalProfit = $metrics['profit'];
        $totalCreditGranted = $metrics['total_credit_granted'];

        // کل هزینه‌های جاری (بدون هزینهٔ برگشت خرید — فروش برگشتی جدا کم شده)
        $expenseBase = Expense::where('atelier_id', $atelierId)
            ->where('type', 'جاری')
            ->whereDate('date', '>=', $start->format('Y-m-d'))
            ->whereDate('date', '<=', $end->format('Y-m-d'));

        $totalExpenses = CustomerCreditExpenseService::excludeFromTotals(clone $expenseBase)->sum('amount');

        $totalIncomes = Income::where('atelier_id', $atelierId)
            ->whereDate('date', '>=', $start->format('Y-m-d'))
            ->whereDate('date', '<=', $end->format('Y-m-d'))
            ->sum('amount');

        // درآمد حاصل از وصول چکِ متصل به فروش در موجودی جداگانه از open_cheques لحاظ می‌شود
        // تا با رفع کسر open_cheques دوباره شمرده نشود.
        $saleLinkedChequeIncomeIds = \App\Models\Cheque::query()
            ->where('atelier_id', $atelierId)
            ->whereNotNull('purchase_id')
            ->whereNotNull('income_id')
            ->pluck('income_id');

        $saleLinkedIncomes = 0.0;
        if ($saleLinkedChequeIncomeIds->isNotEmpty()) {
            $saleLinkedIncomes = (float) Income::where('atelier_id', $atelierId)
                ->whereIn('id', $saleLinkedChequeIncomeIds)
                ->whereDate('date', '>=', $start->format('Y-m-d'))
                ->whereDate('date', '<=', $end->format('Y-m-d'))
                ->sum('amount');
        }

        $from = $start->format('Y-m-d');
        $to = $end->format('Y-m-d');

        $manualPurchases = ManualTrade::sumAmount($atelierId, ManualTrade::TYPE_PURCHASE, $from, $to);
        $manualSales = ManualTrade::sumAmount($atelierId, ManualTrade::TYPE_SALE, $from, $to);

        $incomesForBalance = (float) $totalIncomes - $saleLinkedIncomes + $manualSales;
        $totalIncomes = (float) $totalIncomes + $manualSales;
        $totalExpenses = (float) $totalExpenses + $manualPurchases;
        $chequePayments = (float) ($metrics['cheque_payments'] ?? 0);
        $openCheques = (float) ($metrics['open_cheques'] ?? 0);

        $totalInvoices = Invoice::where('atelier_id', $atelierId)
            ->whereDate('date', '>=', $start->format('Y-m-d'))
            ->whereDate('date', '<=', $end->format('Y-m-d'))
            ->sum('amount');

        $invoiceCashOut = DocumentPaymentService::cashOutflowInRange($atelierId, $from, $to, 'invoices');
        $expenseCashOut = DocumentPaymentService::cashOutflowInRange($atelierId, $from, $to, 'expenses');
        // بدهی واقعی باز (نسیه unsettled) — نه «جمع فاکتور − فقط نقد مغازه»
        // (تبدیل فاکتور→سرمایه و تسویهٔ غیرنقد در فرمول قبلی ماندهٔ جعلی می‌ساخت)
        $invoiceUnpaid = DocumentPaymentService::openInvoiceCreditInRange($atelierId, $from, $to);
        $invoiceCoverage = DocumentPaymentService::invoiceCoverageInRange($atelierId, $from, $to);
        $uncollectedDebts = (float) ($metrics['uncollected_period_debts'] ?? $metrics['uncollected_debts'] ?? 0);
        $uncollectedInstallments = (float) ($metrics['uncollected_installments'] ?? 0);

        // خالص سود = سود - هزینه‌های جاری
        $netProfit = $totalProfit - $totalExpenses;

        // موجودی نقد عملیاتی: فروش تعهدی منهای نسیه/چک باز/قسط و پرداخت فاکتور (نقد+ظهرنویسی+پیش‌پرداخت) و هزینه
        $accountBalance = $netSales + $incomesForBalance - $expenseCashOut - $invoiceCashOut - $manualPurchases
            - $metrics['credit_used_total'] - $chequePayments - $uncollectedDebts - $uncollectedInstallments;

        return [
            'year' => $year,
            'month' => $month,
            'month_name' => $this->getMonthName($month),
            'total_sales' => round($netSales, 2),
            'total_gross_sales' => round($grossSales, 2),
            'total_returns' => round($totalReturns, 2),
            'total_purchases' => round($netPurchase, 2),
            'total_profit' => round($totalProfit, 2),
            'total_expenses' => round($totalExpenses, 2),
            'total_incomes' => round($totalIncomes, 2),
            'total_invoices' => round($totalInvoices, 2),
            'invoice_cash_out' => round($invoiceCashOut, 2),
            'invoice_unpaid' => $invoiceUnpaid,
            'invoice_vat' => $invoiceCoverage['invoice_vat'],
            'invoice_discount' => $invoiceCoverage['invoice_discount'],
            'invoice_payable' => $invoiceCoverage['invoice_payable'],
            'invoice_settled' => $invoiceCoverage['invoice_settled'],
            'invoice_pending_cheque' => $invoiceCoverage['invoice_pending_cheque'],
            'invoice_open_credit' => $invoiceCoverage['invoice_open_credit'],
            'invoice_uncovered' => $invoiceCoverage['invoice_uncovered'],
            'invoice_overpaid' => $invoiceCoverage['invoice_overpaid'],
            'expense_cash_out' => round($expenseCashOut, 2),
            'total_manual_purchases' => round($manualPurchases, 2),
            'total_manual_sales' => round($manualSales, 2),
            'net_profit' => round($netProfit, 2),
            'account_balance' => round($accountBalance, 2),
            'open_cheques' => round($openCheques, 2),
            'cheque_payments' => round($chequePayments, 2),
            'cheques_collected' => round((float) ($metrics['cheques_collected'] ?? 0), 2),
            'credit_earned_from_purchases' => round($metrics['credit_earned_from_purchases'], 2),
            'manual_credit_granted' => round($metrics['manual_credit_granted'], 2),
            'total_credit_granted' => round($totalCreditGranted, 2),
            'card_amount' => round($metrics['card_amount'], 2),
            'cash_amount' => round($metrics['cash_amount'], 2),
            'cash_and_card_total' => round($metrics['cash_and_card_total'], 2),
            'installments_collected' => round($metrics['installments_collected'], 2),
            'total_collected' => round($metrics['total_collected'], 2),
            'uncollected_installments' => round($uncollectedInstallments, 2),
            'uncollected_debts' => round($uncollectedDebts, 2),
            'credit_used_total' => round($metrics['credit_used_total'], 2),
        ];
    }

    /**
     * گزارش شکاف / سرمایه اولیه:
     * هزینه + فاکتور − فروش قابل‌استفاده، به‌همراه سرمایه دفتر ۳۱۱ و بدهی باز بستانکاران.
     * GET /api/financial-report/capital-gap
     * query: scope=all|month , jalali_year, jalali_month
     */
    public function capitalGap(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);

        $scope = (string) $request->input('scope', 'all');
        if (! in_array($scope, ['all', 'month'], true)) {
            $scope = 'all';
        }

        $from = null;
        $to = null;
        $jalaliYear = null;
        $jalaliMonth = null;
        $periodLabel = 'کل دوره';

        if ($scope === 'month') {
            $nowJ = Jalalian::now();
            $jalaliYear = (int) $request->input('jalali_year', $nowJ->getYear());
            $jalaliMonth = (int) $request->input('jalali_month', $nowJ->getMonth());
            if ($jalaliYear < 1300 || $jalaliYear > 1600 || $jalaliMonth < 1 || $jalaliMonth > 12) {
                return response()->json(['message' => 'سال/ماه شمسی نامعتبر است.'], 422);
            }
            try {
                $monthStartJalali = new Jalalian($jalaliYear, $jalaliMonth, 1, 0, 0, 0);
                $days = (int) $monthStartJalali->getMonthDays();
                $from = $monthStartJalali->toCarbon();
                $to = (new Jalalian($jalaliYear, $jalaliMonth, $days, 23, 59, 59))->toCarbon();
            } catch (\Throwable $e) {
                return response()->json(['message' => 'بازه ماه شمسی نامعتبر است.'], 422);
            }
            $periodLabel = $this->getMonthName($jalaliMonth).' '.$jalaliYear;
        }

        $hasVat = Schema::hasColumn('invoices', 'vat_amount');
        $hasDiscount = Schema::hasColumn('invoices', 'discount_amount');
        $invoicePayableExpr = 'GREATEST(0, amount'
            .($hasVat ? ' + COALESCE(vat_amount, 0)' : '')
            .($hasDiscount ? ' - COALESCE(discount_amount, 0)' : '')
            .')';

        $expenseBase = DB::table('expenses')->where('atelier_id', $atelierId);
        if (Schema::hasColumn('expenses', 'credit_source')) {
            $expenseBase->where(function ($q) {
                $q->whereNull('credit_source')
                    ->orWhereNotIn('credit_source', [
                        CustomerCreditExpenseService::SOURCE_LOYALTY,
                        CustomerCreditExpenseService::SOURCE_RETURN,
                        CustomerCreditExpenseService::SOURCE_MANUAL,
                    ]);
            });
        }
        if ($from && $to && Schema::hasColumn('expenses', 'date')) {
            $expenseBase->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString());
        }

        $expensesCurrent = 0.0;
        $expensesCapital = 0.0;
        if (Schema::hasColumn('expenses', 'type')) {
            $expensesCurrent = (float) (clone $expenseBase)->where('type', 'جاری')->sum('amount');
            $expensesCapital = (float) (clone $expenseBase)->where('type', 'سرمایه')->sum('amount');
        }
        $expensesTotal = (float) (clone $expenseBase)->sum('amount');

        $invoiceBase = DB::table('invoices')->where('atelier_id', $atelierId);
        if ($from && $to && Schema::hasColumn('invoices', 'date')) {
            $invoiceBase->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString());
        }
        $invoicesPayable = (float) (clone $invoiceBase)
            ->selectRaw("COALESCE(SUM({$invoicePayableExpr}), 0) as total")
            ->value('total');

        $spendTotal = round($expensesTotal + $invoicesPayable, 2);

        $purchaseBase = Purchase::forAtelier($atelierId);
        if ($from && $to) {
            $purchaseBase->where('created_at', '>=', $from)->where('created_at', '<=', $to);
        }
        $salesGross = (float) (clone $purchaseBase)->sum('total_amount');
        $creditUsed = (float) (clone $purchaseBase)->sum('credit_used');

        $customerDebtUncollected = $this->sumOpenCustomerDebt(
            $atelierId,
            $from?->toDateTimeString(),
            $to?->toDateTimeString()
        );
        $salesUsable = max(0, $salesGross - $creditUsed - $customerDebtUncollected);
        $initialCapitalApprox = round($spendTotal - $salesUsable, 2);
        // سازگاری با فیلد قبلی صفحه
        $capitalGap = round($invoicesPayable - $salesUsable, 2);

        $invoicesPaidFromShop = 0.0;
        $supplierApOpen = 0.0;
        if (Schema::hasTable('document_payments')) {
            $paidQ = DB::table('document_payments as dp')
                ->join('invoices as i', 'i.id', '=', 'dp.invoice_id')
                ->where('i.atelier_id', $atelierId)
                ->where('dp.settled', true)
                ->whereNotNull('dp.shop_account_id');
            $openQ = DB::table('document_payments as dp')
                ->join('invoices as i', 'i.id', '=', 'dp.invoice_id')
                ->where('i.atelier_id', $atelierId)
                ->where('dp.method', DocumentPaymentService::METHOD_CREDIT)
                ->where('dp.settled', false);
            if ($from && $to && Schema::hasColumn('invoices', 'date')) {
                $paidQ->whereDate('i.date', '>=', $from->toDateString())
                    ->whereDate('i.date', '<=', $to->toDateString());
                $openQ->whereDate('i.date', '>=', $from->toDateString())
                    ->whereDate('i.date', '<=', $to->toDateString());
            }
            $invoicesPaidFromShop = (float) $paidQ->sum('dp.amount');
            $supplierApOpen = (float) $openQ->sum('dp.amount');
        }

        $equity311 = 0.0;
        if (Schema::hasTable('accounting_lines')
            && Schema::hasTable('accounting_vouchers')
            && Schema::hasTable('accounting_accounts')) {
            $eq = DB::table('accounting_lines as l')
                ->join('accounting_vouchers as v', 'v.id', '=', 'l.voucher_id')
                ->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
                ->where('v.atelier_id', $atelierId)
                ->where('a.atelier_id', $atelierId)
                ->where(function ($q) {
                    $q->where('a.code', '311')->orWhere('a.code', 'like', '311%');
                });
            if ($from && $to && Schema::hasColumn('accounting_vouchers', 'date')) {
                $eq->whereDate('v.date', '>=', $from->toDateString())
                    ->whereDate('v.date', '<=', $to->toDateString());
            }
            $equity311 = (float) $eq->selectRaw('COALESCE(SUM(l.credit - l.debit), 0) as bal')->value('bal');
        }

        $rows = [
            ['index' => 1, 'key' => 'expenses_current', 'label' => 'هزینه‌های جاری', 'amount' => round($expensesCurrent, 0), 'strong' => false, 'muted' => false],
            ['index' => 2, 'key' => 'expenses_capital', 'label' => 'هزینه‌های سرمایه', 'amount' => round($expensesCapital, 0), 'strong' => false, 'muted' => false],
            ['index' => 3, 'key' => 'expenses_total', 'label' => 'جمع هزینه‌ها', 'amount' => round($expensesTotal, 0), 'strong' => true, 'muted' => false],
            ['index' => 4, 'key' => 'invoices_payable', 'label' => 'فاکتور خرید (با VAT)', 'amount' => round($invoicesPayable, 0), 'strong' => false, 'muted' => false],
            ['index' => 5, 'key' => 'spend_total', 'label' => 'جمع کل خرج (هزینه + فاکتور)', 'amount' => round($spendTotal, 0), 'strong' => true, 'muted' => false],
            ['index' => 6, 'key' => 'sales_total', 'label' => 'فروش کل', 'amount' => round($salesGross, 0), 'strong' => false, 'muted' => false],
            ['index' => 7, 'key' => 'credit_used', 'label' => '− اعتبار مصرف‌شده', 'amount' => round($creditUsed, 0), 'strong' => false, 'muted' => true],
            ['index' => 8, 'key' => 'customer_debt_uncollected', 'label' => '− نسیه مشتری باز', 'amount' => round($customerDebtUncollected, 0), 'strong' => false, 'muted' => true],
            ['index' => 9, 'key' => 'sales_usable', 'label' => 'فروش قابل‌استفاده', 'amount' => round($salesUsable, 0), 'strong' => true, 'muted' => false, 'accent' => true],
            ['index' => 10, 'key' => 'initial_capital_approx', 'label' => 'سرمایه تقریبی (خرج − فروش)', 'amount' => round($initialCapitalApprox, 0), 'strong' => true, 'muted' => false],
            ['index' => 11, 'key' => 'equity_311', 'label' => 'سرمایه ثبت‌شده دفتر (۳۱۱)', 'amount' => round($equity311, 0), 'strong' => true, 'muted' => false],
            ['index' => 12, 'key' => 'supplier_ap_open', 'label' => 'بدهی واقعی باز بستانکاران', 'amount' => round($supplierApOpen, 0), 'strong' => false, 'muted' => false],
        ];

        return response([
            'expenses_current' => round($expensesCurrent, 0),
            'expenses_capital' => round($expensesCapital, 0),
            'expenses_total' => round($expensesTotal, 0),
            'invoices_payable' => round($invoicesPayable, 0),
            'spend_total' => round($spendTotal, 0),
            'sales_total' => round($salesGross, 0),
            'credit_used' => round($creditUsed, 0),
            'customer_debt_uncollected' => round($customerDebtUncollected, 0),
            'sales_usable' => round($salesUsable, 0),
            'initial_capital_approx' => round($initialCapitalApprox, 0),
            'equity_311' => round($equity311, 0),
            'capital_gap' => $capitalGap,
            'invoices_paid_from_shop' => round($invoicesPaidFromShop, 0),
            'supplier_ap_open' => round($supplierApOpen, 0),
            'rows' => $rows,
            'meta' => [
                'atelier_id' => $atelierId,
                'scope' => $scope,
                'period_label' => $periodLabel,
                'jalali_year' => $jalaliYear,
                'jalali_month' => $jalaliMonth,
                'from' => $from ? Jalalian::fromCarbon($from)->format('Y-m-d') : null,
                'to' => $to ? Jalalian::fromCarbon($to)->format('Y-m-d') : null,
                'formula' => [
                    'sales_usable' => 'فروش کل − اعتبار − نسیه مشتری باز',
                    'initial_capital_approx' => 'جمع خرج − فروش قابل‌استفاده',
                    'capital_gap' => 'فاکتور خرید − فروش قابل‌استفاده',
                    'equity_311' => $scope === 'month'
                        ? 'گردش بستانکار−بدهکار حساب ۳۱۱ در ماه'
                        : 'مانده حساب ۳۱۱ در دفتر',
                ],
            ],
        ], 200);
    }

    /**
     * مانده نسیهٔ مشتری روی فروش‌های payment_type=debt (منهای پرداخت‌های بعدی و تسویه).
     * اگر from/to داده شود، فقط فروش‌های همان بازه (created_at).
     */
    private function sumOpenCustomerDebt(int $atelierId, ?string $from = null, ?string $to = null): float
    {
        $query = Purchase::forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('total_amount', '>', 0);
        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }
        $purchases = $query->get([
                'id',
                'total_amount',
                'discount_amount',
                'credit_used',
                'cash_amount',
                'card_amount',
                'is_debt_settled',
                'debt_settled_cash_amount',
                'debt_settled_card_amount',
            ]);

        if ($purchases->isEmpty()) {
            return 0.0;
        }

        $paidByPurchase = [];
        if (Schema::hasTable('purchase_debt_payments')) {
            $cashCol = Schema::hasColumn('purchase_debt_payments', 'cash_amount');
            $cardCol = Schema::hasColumn('purchase_debt_payments', 'card_amount');
            $chequeCol = Schema::hasColumn('purchase_debt_payments', 'cheque_amount');
            $payrollCol = Schema::hasColumn('purchase_debt_payments', 'payroll_deduction_amount');
            $parts = [];
            if ($cashCol) {
                $parts[] = 'COALESCE(cash_amount, 0)';
            }
            if ($cardCol) {
                $parts[] = 'COALESCE(card_amount, 0)';
            }
            if ($chequeCol) {
                $parts[] = 'COALESCE(cheque_amount, 0)';
            }
            if ($payrollCol) {
                $parts[] = 'COALESCE(payroll_deduction_amount, 0)';
            }
            if ($parts !== []) {
                $expr = implode(' + ', $parts);
                $paidByPurchase = DB::table('purchase_debt_payments')
                    ->whereIn('purchase_id', $purchases->pluck('id')->all())
                    ->selectRaw("purchase_id, COALESCE(SUM({$expr}), 0) as paid")
                    ->groupBy('purchase_id')
                    ->pluck('paid', 'purchase_id')
                    ->all();
            }
        }

        $open = 0.0;
        foreach ($purchases as $p) {
            $payable = max(
                0,
                (float) $p->total_amount - (float) ($p->discount_amount ?? 0) - (float) ($p->credit_used ?? 0)
            );
            $collected = (float) ($p->cash_amount ?? 0) + (float) ($p->card_amount ?? 0);
            $collected += (float) ($paidByPurchase[(int) $p->id] ?? 0);
            if ((bool) ($p->is_debt_settled ?? false)) {
                $collected += (float) ($p->debt_settled_cash_amount ?? 0)
                    + (float) ($p->debt_settled_card_amount ?? 0);
            }
            $open += max(0, $payable - $collected);
        }

        return round($open, 2);
    }

    /**
     * نام ماه شمسی
     */
    private function getMonthName(int $month): string
    {
        $months = [
            1 => 'فروردین',
            2 => 'اردیبهشت',
            3 => 'خرداد',
            4 => 'تیر',
            5 => 'مرداد',
            6 => 'شهریور',
            7 => 'مهر',
            8 => 'آبان',
            9 => 'آذر',
            10 => 'دی',
            11 => 'بهمن',
            12 => 'اسفند',
        ];

        return $months[$month] ?? '';
    }
}

