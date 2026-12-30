<?php

namespace App\Services;

use App\Models\DailyShopReconciliation;
use App\Models\DailyShopReconciliationAccountDeposit;
use App\Models\DailyShopReconciliationDeposit;
use App\Models\ShopAccount;
use App\Models\ShopAccountBalanceAdjustment;
use App\Models\AccountingVoucher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

class DailyShopReconciliationService
{
    public const EDITABLE_DAYS_BACK = 30;

    /**
     * گرید روزانه یک ماه  شمسی  (پیش‌فرض: ماه جاری).
     *
     * @return array<string, mixed>
     */
    public static function gridForMonth(int $atelierId, ?int $jalaliYear = null, ?int $jalaliMonth = null): array
    {
        ShopAccount::ensureDefaultsForAtelier($atelierId);

        $now = Jalalian::fromCarbon(Carbon::now('Asia/Tehran'));
        $jalaliYear = $jalaliYear ?? (int) $now->getYear();
        $jalaliMonth = $jalaliMonth ?? (int) $now->getMonth();

        $monthStartJalali = new Jalalian($jalaliYear, $jalaliMonth, 1, 0, 0, 0);
        $daysInMonth = $monthStartJalali->getMonthDays();
        $monthEndJalali = new Jalalian($jalaliYear, $jalaliMonth, $daysInMonth, 23, 59, 59);

        $start = $monthStartJalali->toCarbon()->startOfDay();
        $end = $monthEndJalali->toCarbon()->endOfDay();

        $fromDate = $start->format('Y-m-d');
        $toDate = $end->format('Y-m-d');

        $shopAccounts = self::activeAccounts($atelierId);
        $accountBalances = self::balancesByAccountId($atelierId, $shopAccounts->pluck('id')->all());

        $reconciliations = self::reconciliationsInRange($atelierId, $fromDate, $toDate);
        $resetFrom = self::cumulativeResetFromDate($atelierId);
        $earlierDiscrepancySum = self::openingCumulativeForMonth($atelierId, $fromDate, $toDate, $resetFrom);

        $cumulative = $earlierDiscrepancySum;
        $checks = DailyBalanceCheck::latestInMonth($atelierId, $fromDate, $toDate);
        $daily = [];
        $periodTotalSales = 0.0;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dayCarbon = (new Jalalian($jalaliYear, $jalaliMonth, $day, 0, 0, 0))
                ->toCarbon()
                ->startOfDay();
            $dateKey = $dayCarbon->format('Y-m-d');

            if ($resetFrom && $dateKey === $resetFrom) {
                $cumulative = 0.0;
            }

            $daily[] = self::buildDayRow(
                $atelierId,
                $dayCarbon,
                $dateKey,
                $reconciliations,
                $cumulative,
                $shopAccounts
            );

            $daily[count($daily) - 1]['balance_difference_count'] = $checks[$dateKey] ?? null;
            $last = $daily[count($daily) - 1];
            $periodTotalSales += (float) $last['total_sales'];
            $cumulative = (float) $last['cumulative_discrepancy'];
        }

        $isCurrentMonth = $jalaliYear === (int) $now->getYear()
            && $jalaliMonth === (int) $now->getMonth();

        return [
            'filter' => [
                'year' => $jalaliYear,
                'month' => $jalaliMonth,
                'month_name' => self::jalaliMonthName($jalaliMonth),
                'is_current_month' => $isCurrentMonth,
            ],
            'days_in_month' => $daysInMonth,
            'editable_days_back' => self::EDITABLE_DAYS_BACK,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'from_date_jalali' => $monthStartJalali->format('Y-m-d'),
            'to_date_jalali' => $monthEndJalali->format('Y-m-d'),
            'period_total_sales' => round($periodTotalSales, 2),
            'opening_cumulative_discrepancy' => round($earlierDiscrepancySum, 2),
            'closing_cumulative_discrepancy' => round($cumulative, 2),
            'period_start' => $resetFrom,
            'period_start_jalali' => $resetFrom
                ? Jalalian::fromCarbon(Carbon::parse($resetFrom))->format('Y-m-d')
                : null,
            'shop_accounts' => $shopAccounts->map(fn (ShopAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'sort_order' => (int) $a->sort_order,
                'legacy_slot' => $a->legacy_slot,
                'balance' => round((float) ($accountBalances[$a->id] ?? 0), 2),
            ])->values()->all(),
            'daily' => $daily,
            'rows' => $daily,
        ];
    }

    /**
     * @param  Collection<string, DailyShopReconciliation>  $reconciliations
     * @param  Collection<int, ShopAccount>  $shopAccounts
     * @return array<string, mixed>
     */
    protected static function buildDayRow(
        int $atelierId,
        Carbon $dayCarbon,
        string $dateKey,
        Collection $reconciliations,
        float $cumulative,
        Collection $shopAccounts
    ): array {
        $editable = self::isDateEditable($dateKey);
        $recon = $reconciliations->get($dateKey);

        $emptyDeposits = $shopAccounts->map(fn (ShopAccount $a) => [
            'shop_account_id' => $a->id,
            'name' => $a->name,
            'legacy_slot' => $a->legacy_slot,
            'amount' => 0.0,
            'deposit_record_id' => null,
        ])->values()->all();

        $row = [
            'date' => $dateKey,
            'date_jalali' => Jalalian::fromCarbon($dayCarbon)->format('Y-m-d'),
            'day_of_month' => (int) Jalalian::fromCarbon($dayCarbon)->getDay(),
            'total_sales' => 0.0,
            'gross_sales' => 0.0,
            'total_returns' => 0.0,
            'card_amount' => 0.0,
            'cash_amount' => 0.0,
            'cash_and_card_total' => 0.0,
            'till_paid_out' => 0.0,
            'expected_deposit' => 0.0,
            'installments_collected' => 0.0,
            'total_collected' => 0.0,
            'discount_given' => 0.0,
            'credit_used_total' => 0.0,
            'settlement_total' => 0.0,
            'accounts' => [],
            'uncollected_installments' => 0.0,
            'uncollected_debts' => 0.0,
            'uncollected_cheques' => 0.0,
            'cheque_payments' => 0.0,
            'cheques_collected' => 0.0,
            'open_debt' => 0.0,
            'open_cheques' => 0.0,
            'debts_collected' => 0.0,
            'purchases_count' => 0,
            'deposit_account_1' => 0.0,
            'deposit_account_2' => 0.0,
            'deposit_cash' => 0.0,
            'account_deposits' => $emptyDeposits,
            'deposited_total' => 0.0,
            'daily_discrepancy' => null,
            'cumulative_discrepancy' => round($cumulative, 2),
            'editable' => $editable,
            'is_closed' => false,
            'notes' => null,
            'user_name' => null,
            'reconciliation_id' => null,
            'deposit_ids' => null,
            'sales_lite' => true,
        ];

        // روز بسته‌شده: فقط اسنپ‌شات ذخیره‌شده — بدون محاسبهٔ زندهٔ فروش (گرید سریع‌تر)
        if ($recon) {
            $row['total_sales'] = (float) $recon->total_sales;
            $row['card_amount'] = (float) $recon->card_amount;
            $row['cash_amount'] = (float) $recon->cash_amount;
            $row['cash_and_card_total'] = round((float) $recon->card_amount + (float) $recon->cash_amount, 2);
            $row['installments_collected'] = (float) $recon->installments_collected;
            $row['total_collected'] = (float) $recon->total_collected;
            $row['credit_used_total'] = (float) $recon->credit_used_total;
            $row['settlement_total'] = (float) $recon->settlement_total;
            $row['discount_given'] = (float) ($recon->discount_given ?? 0);

            $savedDeposits = self::accountDepositsForReconciliation($recon, $shopAccounts);
            $row['account_deposits'] = $savedDeposits;
            $row['deposit_account_1'] = self::amountForLegacySlot($savedDeposits, ShopAccount::LEGACY_ACCOUNT_1, (float) $recon->deposit_account_1);
            $row['deposit_account_2'] = self::amountForLegacySlot($savedDeposits, ShopAccount::LEGACY_ACCOUNT_2, (float) $recon->deposit_account_2);
            $row['deposit_cash'] = (float) $recon->deposit_cash;
            $row['deposited_total'] = (float) $recon->deposited_total;
            $snapshot = $recon->collection_breakdown ?? [];
            $row['pos_activity'] = $snapshot['pos_activity'] ?? null;
            $row['expected_deposit'] = $row['pos_activity']
                ?? round((float) $recon->deposited_total - (float) $recon->daily_discrepancy, 2);
            $row['cheques_collected'] = $snapshot['cheques_collected'] ?? null;
            $row['debts_collected'] = $snapshot['debts_collected'] ?? null;
            $row['daily_discrepancy'] = (float) $recon->daily_discrepancy;
            $row['is_closed'] = true;
            $row['notes'] = $recon->notes;
            $row['user_name'] = $recon->user_name;
            $row['reconciliation_id'] = $recon->id;
            $row['deposit_ids'] = [
                'account_1' => $recon->deposit_record_account_1_id,
                'account_2' => $recon->deposit_record_account_2_id,
                'cash' => $recon->deposit_record_cash_id,
                'by_account' => collect($savedDeposits)
                    ->mapWithKeys(fn ($d) => [$d['shop_account_id'] => $d['deposit_record_id']])
                    ->all(),
            ];
            $cumulative += (float) $row['daily_discrepancy'];
            $row['cumulative_discrepancy'] = round($cumulative, 2);
            $row['updated_at'] = $recon->updated_at
                ? Jalalian::fromCarbon(
                    Carbon::parse($recon->getRawOriginal('updated_at'))->setTimezone('Asia/Tehran')
                )->format('Y-m-d H:i:s')
                : null;

            return $row;
        }

        // روز بازِ قابل‌ویرایش: فروش زنده فقط برای پیش‌نمایش اختلاف (جزئیات کامل در مودال از show می‌آید)
        if ($editable) {
            $metrics = ShopSalesReportService::salesAndProfitForDate($atelierId, $dayCarbon);
            $tillPaidOut = ShopAccountBalanceService::tillPaidOnDate($atelierId, $dateKey);
            $row['total_sales'] = (float) $metrics['sales'];
            $row['gross_sales'] = (float) ($metrics['gross_sales'] ?? $metrics['sales']);
            $row['total_returns'] = (float) $metrics['returns'];
            $row['card_amount'] = (float) $metrics['card_amount'];
            $row['cash_amount'] = (float) $metrics['cash_amount'];
            $row['cash_and_card_total'] = (float) $metrics['cash_and_card_total'];
            $row['till_paid_out'] = $tillPaidOut;
            $row['pos_activity'] = AccountingTreasuryPoster::posActivity($atelierId, $dateKey);
            $row['expected_deposit'] = $row['pos_activity'] ?? round(max(0, (float) $metrics['total_collected'] - $tillPaidOut), 2);
            $row['cheques_collected'] = (float) $metrics['cheques_collected'];
            $row['installments_collected'] = (float) $metrics['installments_collected'];
            $row['total_collected'] = (float) $metrics['total_collected'];
            $row['discount_given'] = (float) $metrics['discount_given'];
            $row['credit_used_total'] = (float) $metrics['credit_used_total'];
            $row['settlement_total'] = (float) $metrics['settlement_total'];
            $row['debts_collected'] = (float) ($metrics['debts_collected'] ?? 0);
            $row['uncollected_debts'] = (float) ($metrics['uncollected_debts'] ?? 0);
            $row['sales_lite'] = false;
        }

        return $row;
    }

    /**
     * @param  Collection<int, ShopAccount>  $shopAccounts
     * @return array<int, array<string, mixed>>
     */
    protected static function accountDepositsForReconciliation(
        DailyShopReconciliation $recon,
        Collection $shopAccounts
    ): array {
        $byAccountId = collect();
        if (Schema::hasTable('daily_shop_reconciliation_account_deposits')) {
            $byAccountId = DailyShopReconciliationAccountDeposit::query()
                ->where('reconciliation_id', $recon->id)
                ->get()
                ->keyBy('shop_account_id');
        }

        return $shopAccounts->map(function (ShopAccount $account) use ($recon, $byAccountId) {
            $line = $byAccountId->get($account->id);

            $legacyAmount = 0.0;
            $legacyDepositRecordId = null;
            if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1) {
                $legacyAmount = (float) $recon->deposit_account_1;
                $legacyDepositRecordId = $recon->deposit_record_account_1_id;
            } elseif ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_2) {
                $legacyAmount = (float) $recon->deposit_account_2;
                $legacyDepositRecordId = $recon->deposit_record_account_2_id;
            }

            if ($line) {
                $amount = (float) $line->amount;
                // اگر ردیف جدید خالی است ولی ستون قدیمی مقدار دارد
                if ($amount <= 0 && $legacyAmount > 0) {
                    $amount = $legacyAmount;
                }

                return [
                    'shop_account_id' => $account->id,
                    'name' => $account->name,
                    'legacy_slot' => $account->legacy_slot,
                    'amount' => $amount,
                    'deposit_record_id' => $line->deposit_record_id ?: $legacyDepositRecordId,
                ];
            }

            return [
                'shop_account_id' => $account->id,
                'name' => $account->name,
                'legacy_slot' => $account->legacy_slot,
                'amount' => $legacyAmount,
                'deposit_record_id' => $legacyDepositRecordId,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $deposits
     */
    protected static function amountForLegacySlot(array $deposits, string $slot, float $fallback): float
    {
        foreach ($deposits as $deposit) {
            if (($deposit['legacy_slot'] ?? null) === $slot) {
                return (float) $deposit['amount'];
            }
        }

        return $fallback;
    }

    protected static function jalaliMonthName(int $month): string
    {
        $months = [
            1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر',
            5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان',
            9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند',
        ];

        return $months[$month] ?? '';
    }

    /**
     * @return Collection<string, DailyShopReconciliation>
     */
    protected static function reconciliationsInRange(int $atelierId, string $fromDate, string $toDate): Collection
    {
        if (! Schema::hasTable('daily_shop_reconciliations')) {
            return collect();
        }

        return DailyShopReconciliation::query()
            ->where('atelier_id', $atelierId)
            ->whereBetween('date', [$fromDate, $toDate])
            ->when(
                Schema::hasTable('daily_shop_reconciliation_account_deposits'),
                fn ($q) => $q->with(['accountDeposits'])
            )
            ->get()
            ->keyBy(fn (DailyShopReconciliation $r) => Carbon::parse($r->getRawOriginal('date'))->format('Y-m-d'));
    }

    protected static function sumEarlierDiscrepancy(int $atelierId, string $fromDate, ?string $notBefore = null): float
    {
        if (! Schema::hasTable('daily_shop_reconciliations')) {
            return 0.0;
        }

        $query = DailyShopReconciliation::query()
            ->where('atelier_id', $atelierId)
            ->where('date', '<', $fromDate);
        if ($notBefore) {
            $query->where('date', '>=', $notBefore);
        }

        return (float) $query->sum('daily_discrepancy');
    }

    /**
     * از این تاریخ (شامل خود روز) اختلاف روزهای بسته/اصلاح‌شده به تجمعی جدید نمی‌آید.
     */
    protected static function cumulativeResetFromDate(int $atelierId): ?string
    {
        $dates = [];

        $periodStart = AccountingPeriodCloseService::openPeriodStartGregorian($atelierId);
        if ($periodStart) {
            $dates[] = $periodStart->format('Y-m-d');
        }

        if (Schema::hasTable('shop_account_balance_adjustments')) {
            $adj = ShopAccountBalanceAdjustment::query()
                ->where('atelier_id', $atelierId)
                ->max('date');
            if ($adj) {
                $dates[] = Carbon::parse($adj)->toDateString();
            }
        }

        if (AccountingVoucher::tablesReady()) {
            $voucherDate = AccountingVoucher::query()
                ->forAtelier($atelierId)
                ->posted()
                ->where('source_type', AccountingVoucher::SOURCE_BALANCE_ADJUST)
                ->max('date');
            if ($voucherDate) {
                $dates[] = Carbon::parse($voucherDate)->toDateString();
            }
        }

        if ($dates === []) {
            return null;
        }

        return max($dates);
    }

    protected static function openingCumulativeForMonth(
        int $atelierId,
        string $fromDate,
        string $toDate,
        ?string $periodStartDate
    ): float {
        if (! $periodStartDate) {
            return self::sumEarlierDiscrepancy($atelierId, $fromDate);
        }

        if ($toDate < $periodStartDate) {
            return self::sumEarlierDiscrepancy($atelierId, $fromDate);
        }

        if ($fromDate > $periodStartDate) {
            return self::sumEarlierDiscrepancy($atelierId, $fromDate, $periodStartDate);
        }

        return 0.0;
    }

    /**
     * حساب‌های اصلی فروشگاه — تنخواه‌ها در تطبیق روزانه واریز نمی‌گیرند.
     *
     * @return Collection<int, ShopAccount>
     */
    public static function activeAccounts(int $atelierId): Collection
    {
        if (! Schema::hasTable('shop_accounts')) {
            return collect();
        }

        ShopAccount::ensureDefaultsForAtelier($atelierId);

        return ShopAccount::query()
            ->forAtelier($atelierId)
            ->active()
            ->when(
                Schema::hasColumn('shop_accounts', 'type'),
                fn ($q) => $q->shopType()
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * موجودی خالص هر حساب (واریز − شارژ تنخواه − هزینه/فاکتور پرداخت‌شده از آن).
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    public static function balancesByAccountId(int $atelierId, array $accountIds): array
    {
        return ShopAccountBalanceService::balances($atelierId, $accountIds);
    }

    /**
     * @param  array<int>  $accountIds
     * @return array<int, array<string, float>>
     */
    public static function balanceBreakdown(int $atelierId, array $accountIds): array
    {
        return ShopAccountBalanceService::breakdown($atelierId, $accountIds);
    }

    /**
     * ثبت یا ویرایش تطبیق یک روز — واریز به حساب‌های فروشگاه + نقدی.
     *
     * @param  array{
     *   account_deposits?: array<int, array{shop_account_id: int|string, amount: float|int|string}>,
     *   deposit_account_1?: float|int|string,
     *   deposit_account_2?: float|int|string,
     *   deposit_cash: float|int|string,
     *   notes?: ?string
     * }  $deposits
     */
    public static function upsert(
        int $atelierId,
        string $dateKey,
        array $deposits,
        string $userName,
        ?string $notes = null
    ): DailyShopReconciliation {
        if (! Schema::hasTable('daily_shop_reconciliations')) {
            throw new \RuntimeException(
                'جدول daily_shop_reconciliations وجود ندارد. migration یا فایل SQL را اجرا کنید.'
            );
        }

        if (! Schema::hasTable('daily_shop_reconciliation_deposits')) {
            throw new \RuntimeException(
                'جدول daily_shop_reconciliation_deposits وجود ندارد. migration یا فایل SQL را اجرا کنید.'
            );
        }

        if (! self::isDateEditable($dateKey)) {
            throw new \InvalidArgumentException(
                'فقط تا '.self::EDITABLE_DAYS_BACK.' روز قبل از امروز قابل ویرایش است.'
            );
        }

        ShopAccount::ensureDefaultsForAtelier($atelierId);
        $shopAccounts = self::activeAccounts($atelierId);
        if ($shopAccounts->isEmpty()) {
            throw new \RuntimeException('هیچ حساب فعالی برای فروشگاه تعریف نشده است.');
        }

        $resolvedAccountAmounts = self::resolveAccountAmounts($atelierId, $shopAccounts, $deposits);
        $depositCash = round((float) ($deposits['deposit_cash'] ?? 0), 2);
        $accountsTotal = round(array_sum($resolvedAccountAmounts), 2);

        $dateCarbon = Carbon::parse($dateKey, 'Asia/Tehran')->startOfDay();
        $dateGregorian = $dateCarbon->format('Y-m-d');

        // واریز حساب‌های غیرفعالِ همان روز (برای حفظ داده و محاسبهٔ جمع)
        $inactivePreservedTotal = 0.0;
        $existingRecon = DailyShopReconciliation::query()
            ->where('atelier_id', $atelierId)
            ->whereDate('date', $dateGregorian)
            ->first();
        if ($existingRecon && Schema::hasTable('daily_shop_reconciliation_account_deposits')) {
            $activeIds = $shopAccounts->pluck('id')->all();
            $inactivePreservedTotal = (float) DailyShopReconciliationAccountDeposit::query()
                ->where('reconciliation_id', $existingRecon->id)
                ->when($activeIds !== [], fn ($q) => $q->whereNotIn('shop_account_id', $activeIds))
                ->sum('amount');
        }

        $depositedTotal = round($accountsTotal + $depositCash + $inactivePreservedTotal, 2);

        $metrics = ShopSalesReportService::salesAndProfitForDate($atelierId, $dateCarbon);
        $totalCollected = (float) $metrics['total_collected'];
        $tillPaidOut = ShopAccountBalanceService::tillPaidOnDate($atelierId, $dateGregorian);
        $expectedDeposit = round(max(0, $totalCollected - $tillPaidOut), 2);


        $dateJalali = Jalalian::fromCarbon($dateCarbon)->format('Y-m-d');

        $legacy1 = 0.0;
        $legacy2 = 0.0;
        foreach ($shopAccounts as $account) {
            $amount = $resolvedAccountAmounts[$account->id] ?? 0.0;
            if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1) {
                $legacy1 = $amount;
            } elseif ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_2) {
                $legacy2 = $amount;
            }
        }

        return DB::transaction(function () use (
            $atelierId,
            $dateGregorian,
            $dateJalali,
            $metrics,
            $shopAccounts,
            $resolvedAccountAmounts,
            $legacy1,
            $legacy2,
            $depositCash,
            $depositedTotal,
            $totalCollected,
            $expectedDeposit,
            $userName,
            $notes
        ) {
            AccountingVoucherService::lockAtelier($atelierId);
            if (AccountingPeriodCloseService::closeDateCovering($atelierId, $dateGregorian)) {
                throw new \InvalidArgumentException('دوره مالی بسته شده است.');
            }
            $posActivity = AccountingTreasuryPoster::posActivity($atelierId, $dateGregorian);
            $dailyDiscrepancy = $posActivity === null
                ? round($depositedTotal - $expectedDeposit, 2)
                : round($depositedTotal - $depositCash - $posActivity, 2);
            $recon = DailyShopReconciliation::query()
                ->where('atelier_id', $atelierId)
                ->whereDate('date', $dateGregorian)
                ->first();

            $payload = [
                'atelier_id' => $atelierId,
                'date' => $dateGregorian,
                'total_sales' => $metrics['sales'],
                'card_amount' => $metrics['card_amount'],
                'cash_amount' => $metrics['cash_amount'],
                'installments_collected' => $metrics['installments_collected'],
                'total_collected' => $totalCollected,
                'credit_used_total' => $metrics['credit_used_total'],
                'settlement_total' => $metrics['settlement_total'],
                'discount_given' => $metrics['discount_given'],
                'deposit_account_1' => $legacy1,
                'deposit_account_2' => $legacy2,
                'deposit_cash' => $depositCash,
                'deposited_total' => $depositedTotal,
                'daily_discrepancy' => $dailyDiscrepancy,
                'notes' => $notes,
                'user_name' => $userName,
            ];

            if (Schema::hasColumn('daily_shop_reconciliations', 'collection_breakdown')) {
                $payload['collection_breakdown'] = [
                    'pos_activity' => $posActivity,
                    'cheques_collected' => (float) $metrics['cheques_collected'],
                    'debts_collected' => (float) $metrics['debts_collected'],
                ];
            }

            if ($recon) {
                $recon->fill($payload);
            } else {
                $recon = new DailyShopReconciliation($payload);
            }

            // نقدی (مثل قبل)
            if ($depositCash > 0) {
                $recon->deposit_record_cash_id = self::syncDeposit(
                    $recon->deposit_record_cash_id,
                    $atelierId,
                    $dateGregorian,
                    $depositCash,
                    'واریز روزانه '.$dateJalali.' — نقدی',
                    $userName,
                    $notes,
                    null
                );
            } else {
                if ($recon->deposit_record_cash_id) {
                    DailyShopReconciliationDeposit::where('id', $recon->deposit_record_cash_id)->delete();
                }
                $recon->deposit_record_cash_id = null;
            }

            $recon->save();

            $existingLines = Schema::hasTable('daily_shop_reconciliation_account_deposits')
                ? DailyShopReconciliationAccountDeposit::query()
                    ->where('reconciliation_id', $recon->id)
                    ->get()
                    ->keyBy('shop_account_id')
                : collect();

            // Free all edited allocations first, including moves between two banks.
            foreach ($existingLines as $line) {
                $id = (int) $line->shop_account_id;
                if (isset($resolvedAccountAmounts[$id])
                    && round((float) $line->amount, 2) !== $resolvedAccountAmounts[$id]) {
                    AccountingTreasuryPoster::voidReconDeposit($atelierId, (int) $line->id);
                }
            }

            foreach ($shopAccounts as $account) {
                $amount = round((float) ($resolvedAccountAmounts[$account->id] ?? 0), 2);
                $line = $existingLines->get($account->id);
                $depositRecordId = $line ? $line->deposit_record_id : null;

                // سازگاری با ستون‌های قدیمی
                if (! $depositRecordId) {
                    if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1) {
                        $depositRecordId = $recon->deposit_record_account_1_id;
                    } elseif ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_2) {
                        $depositRecordId = $recon->deposit_record_account_2_id;
                    }
                }

                if ($amount > 0) {
                    $depositRecordId = self::syncDeposit(
                        $depositRecordId,
                        $atelierId,
                        $dateGregorian,
                        $amount,
                        'واریز روزانه '.$dateJalali.' — '.$account->name,
                        $userName,
                        $notes,
                        $account->id
                    );

                    if (Schema::hasTable('daily_shop_reconciliation_account_deposits')) {
                        $depositRow = DailyShopReconciliationAccountDeposit::query()->updateOrCreate(
                            [
                                'reconciliation_id' => $recon->id,
                                'shop_account_id' => $account->id,
                            ],
                            [
                                'amount' => $amount,
                                'deposit_record_id' => $depositRecordId,
                            ]
                        );
                        AccountingTreasuryPoster::syncReconDeposit($depositRow, $atelierId, $dateGregorian);
                    }
                } else {
                    if ($depositRecordId) {
                        DailyShopReconciliationDeposit::where('id', $depositRecordId)->delete();
                    }
                    if ($line) {
                        AccountingTreasuryPoster::voidReconDeposit($atelierId, (int) $line->id);
                        $line->delete();
                    }
                    $depositRecordId = null;
                }

                if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1) {
                    $recon->deposit_record_account_1_id = $depositRecordId;
                } elseif ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_2) {
                    $recon->deposit_record_account_2_id = $depositRecordId;
                }
            }

            // خطوط حساب‌های غیرفعال دست‌نخورده می‌مانند تا دادهٔ قبلی حفظ شود

            $recon->save();

            return $recon->fresh(['accountDeposits']);
        });
    }

    /**
     * @param  Collection<int, ShopAccount>  $shopAccounts
     * @param  array<string, mixed>  $deposits
     * @return array<int, float> shop_account_id => amount
     */
    protected static function resolveAccountAmounts(int $atelierId, Collection $shopAccounts, array $deposits): array
    {
        $amounts = [];
        foreach ($shopAccounts as $account) {
            $amounts[$account->id] = 0.0;
        }

        if (! empty($deposits['account_deposits']) && is_array($deposits['account_deposits'])) {
            $validIds = $shopAccounts->pluck('id')->all();
            foreach ($deposits['account_deposits'] as $row) {
                $accountId = (int) ($row['shop_account_id'] ?? 0);
                if (! in_array($accountId, $validIds, true)) {
                    throw new \InvalidArgumentException('شناسه حساب نامعتبر است: '.$accountId);
                }
                $amounts[$accountId] = round((float) ($row['amount'] ?? 0), 2);
            }

            return $amounts;
        }

        // سازگاری با API قدیمی: deposit_account_1 / deposit_account_2
        foreach ($shopAccounts as $account) {
            if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1 && array_key_exists('deposit_account_1', $deposits)) {
                $amounts[$account->id] = round((float) $deposits['deposit_account_1'], 2);
            }
            if ($account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_2 && array_key_exists('deposit_account_2', $deposits)) {
                $amounts[$account->id] = round((float) $deposits['deposit_account_2'], 2);
            }
        }

        return $amounts;
    }

    public static function isDateEditable(string $dateKey): bool
    {
        $date = Carbon::parse($dateKey, 'Asia/Tehran')->startOfDay();
        $today = Carbon::now('Asia/Tehran')->startOfDay();
        $min = $today->copy()->subDays(self::EDITABLE_DAYS_BACK);

        return $date->gte($min) && $date->lte($today);
    }

    protected static function syncDeposit(
        ?int $depositRecordId,
        int $atelierId,
        string $dateGregorian,
        float $amount,
        string $title,
        string $userName,
        ?string $notes,
        ?int $shopAccountId = null
    ): int {
        $fields = [
            'amount' => $amount,
            'title' => $title,
            'description' => $notes,
            'date' => $dateGregorian,
            'user_name' => $userName,
            'atelier_id' => $atelierId,
        ];

        if ($shopAccountId !== null && Schema::hasColumn('daily_shop_reconciliation_deposits', 'shop_account_id')) {
            $fields['shop_account_id'] = $shopAccountId;
        }

        if ($depositRecordId) {
            $deposit = DailyShopReconciliationDeposit::find($depositRecordId);
            if ($deposit) {
                $deposit->update($fields);

                return (int) $deposit->id;
            }
        }

        $deposit = DailyShopReconciliationDeposit::create($fields);

        return (int) $deposit->id;
    }
}
