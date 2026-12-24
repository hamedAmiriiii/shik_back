<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingVoucher;
use App\Models\DailyShopReconciliationAccountDeposit;
use App\Models\DocumentPayment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\ManualTrade;
use App\Models\Cheque;
use App\Models\PurchaseDebtPayment;
use App\Models\PurchaseItemReturn;
use App\Models\ShopAccount;
use App\Models\ShopAccountBalanceAdjustment;
use App\Models\ShopAccountTransfer;
use App\Models\ShopPartnerCapitalMovement;
use App\Models\ShopPartnerSettlement;
use App\Services\ChartOfAccountsSeeder;
use App\Services\DocumentPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * موجودی حساب‌های فروشگاه و تنخواه.
 *
 * حساب فروشگاه: واریزهای تطبیق روزانه − شارژ تنخواه − هزینه/فاکتور پرداخت‌شده از آن
 *               − برگشت فروش از حساب − تقسیم سود شرکا ± گردش سرمایه شرکا + اصلاح مانده واقعی
 * وصول نسیه معمولاً اول صندوق/کارتخوان است و با تطبیق واریز می‌شود.
 * وصول چک دریافتی اگر مقصد بانک/تنخواه باشد مستقیم همان حساب را شارژ می‌کند.
 * تنخواه: شارژ دریافتی − هزینه/فاکتور پرداخت‌شده از آن − برگشت/برداشت‌های مشابه + اصلاح مانده
 * صندوق نقد: مانده دفتر حسابداری (۱۱۱۰۱)
 */
class ShopAccountBalanceService
{
    /**
     * تفکیک کامل موجودی برای مجموعه‌ای از حساب‌ها.
     *
     * @param  array<int>  $accountIds
     * @return array<int, array{deposits: float, transfers_in: float, transfers_out: float, expenses: float, invoices: float, balance: float}>
     */
    public static function breakdown(int $atelierId, array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $result = [];
        foreach ($accountIds as $id) {
            $result[(int) $id] = [
                'deposits' => 0.0,
                'transfers_in' => 0.0,
                'transfers_out' => 0.0,
                'expenses' => 0.0,
                'invoices' => 0.0,
                'manual_purchases' => 0.0,
                'manual_sales' => 0.0,
                'cheque_clears' => 0.0,
                'debt_collections' => 0.0,
                'sale_return_refunds' => 0.0,
                'partner_settlements' => 0.0,
                'partner_capital' => 0.0,
                'adjustments' => 0.0,
                'balance' => 0.0,
            ];
        }

        foreach (self::depositTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['deposits'] = $total;
            }
        }

        [$transfersIn, $transfersOut] = self::transferTotals($atelierId, $accountIds);
        foreach ($transfersIn as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['transfers_in'] = $total;
            }
        }
        foreach ($transfersOut as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['transfers_out'] = $total;
            }
        }

        foreach (self::spendingTotals('expenses', $atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['expenses'] = $total;
            }
        }

        foreach (self::spendingTotals('invoices', $atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['invoices'] = $total;
            }
        }

        foreach (self::tradeTotals($atelierId, $accountIds, ManualTrade::TYPE_PURCHASE) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['manual_purchases'] = $total;
            }
        }

        foreach (self::tradeTotals($atelierId, $accountIds, ManualTrade::TYPE_SALE) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['manual_sales'] = $total;
            }
        }

        // فقط وصول‌های قدیمی که مستقیم به حساب خورده‌اند؛ وصول جدید از صندوق/تطبیق می‌آید.
        foreach (self::receivedChequeClearTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['cheque_clears'] = $total;
            }
        }

        foreach (self::debtCollectionTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['debt_collections'] = $total;
            }
        }

        foreach (self::saleReturnRefundTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['sale_return_refunds'] = $total;
            }
        }

        foreach (self::partnerSettlementTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['partner_settlements'] = $total;
            }
        }

        foreach (self::partnerCapitalTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['partner_capital'] = $total;
            }
        }

        foreach (self::adjustmentTotals($atelierId, $accountIds) as $id => $total) {
            if (isset($result[$id])) {
                $result[$id]['adjustments'] = $total;
            }
        }

        foreach ($result as $id => $row) {
            $chequeClears = (float) ($row['cheque_clears'] ?? 0);
            $debtCollections = (float) ($row['debt_collections'] ?? 0);
            $saleReturns = (float) ($row['sale_return_refunds'] ?? 0);
            $partnerSettlements = (float) ($row['partner_settlements'] ?? 0);
            $partnerCapital = (float) ($row['partner_capital'] ?? 0);
            $adjustments = (float) ($row['adjustments'] ?? 0);
            $result[$id]['balance'] = round(
                $row['deposits'] + $row['transfers_in'] + $row['manual_sales'] + $chequeClears + $debtCollections + $adjustments
                    + $partnerCapital
                    - $row['transfers_out'] - $row['expenses'] - $row['invoices'] - $row['manual_purchases']
                    - $saleReturns - $partnerSettlements,
                2
            );
        }

        self::overlayTillLedgerBalances($atelierId, $result);

        return $result;
    }

    /**
     * موجودی صندوق نقد = مانده دفتر ۱۱۱۰۱ (فقط فروش/وصول نقد − واریز نقد تطبیق − پرداخت از صندوق).
     * مبلغ کارت در ۱۱۱۰۲ می‌ماند تا به حساب فروشگاه واریز شود.
     *
     * @param  array<int, array<string, float>>  $result
     */
    protected static function overlayTillLedgerBalances(int $atelierId, array &$result): void
    {
        if ($result === [] || ! Schema::hasTable('accounting_lines') || ! Schema::hasTable('accounting_vouchers')) {
            return;
        }

        $tillIds = ShopAccount::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('type', ShopAccount::TYPE_TILL)
                    ->orWhere('legacy_slot', ShopAccount::LEGACY_TILL);
            })
            ->pluck('id')
            ->all();
        $tillIds = array_values(array_intersect($tillIds, array_keys($result)));
        if ($tillIds === []) {
            return;
        }

        $balance = AccountingLedger::netDebit($atelierId, ChartOfAccountsSeeder::CODE_TILL);
        foreach ($tillIds as $id) {
            $result[$id]['balance'] = $balance;
        }
    }

    /**
     * پرداخت نقد از صندوق در یک روز (برای تطبیق: ماندهٔ قابل واریز به بانک).
     */
    public static function tillPaidOnDate(int $atelierId, string $date): float
    {
        $tillIds = ShopAccount::query()
            ->forAtelier($atelierId)
            ->where(function ($q) {
                $q->where('type', ShopAccount::TYPE_TILL)
                    ->orWhere('legacy_slot', ShopAccount::LEGACY_TILL);
            })
            ->pluck('id')
            ->all();
        if ($tillIds === []) {
            return 0.0;
        }

        $total = 0.0;
        foreach (['expenses' => Expense::class, 'invoices' => Invoice::class] as $table => $model) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shop_account_id')) {
                continue;
            }
            $fk = $table === 'expenses' ? 'expense_id' : 'invoice_id';
            $legacy = $model::query()
                ->where('atelier_id', $atelierId)
                ->whereIn('shop_account_id', $tillIds)
                ->whereDate('date', $date)
                ->when(
                    Schema::hasColumn($table, 'payment_status'),
                    fn ($q) => $q->where('payment_status', 'paid')
                );
            if (Schema::hasTable('document_payments')) {
                $legacy->whereNotIn('id', function ($q) use ($fk) {
                    $q->select($fk)->from('document_payments')->whereNotNull($fk);
                });
            }
            $total += (float) $legacy->sum('amount');
            if (Schema::hasTable('document_payments')) {
                $total += (float) DocumentPayment::query()
                    ->where('atelier_id', $atelierId)
                    ->where('settled', true)
                    ->whereIn('shop_account_id', $tillIds)
                    ->whereNotNull($fk)
                    ->whereDate('created_at', $date)
                    ->sum('amount');
            }
        }

        return round($total, 2);
    }

    /**
     * فقط موجودی نهایی هر حساب.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    public static function balances(int $atelierId, array $accountIds): array
    {
        return array_map(
            fn (array $row) => $row['balance'],
            self::breakdown($atelierId, $accountIds)
        );
    }

    /**
     * جمع نقد عملیاتی فعال: صندوق + حساب‌های فروشگاه + تنخواه.
     * حساب غیرفعال (حذف‌شده) داخل این جمع نیست.
     */
    public static function listedShopCashTotal(int $atelierId): float
    {
        if ($atelierId <= 0 || ! Schema::hasTable('shop_accounts')) {
            return 0.0;
        }

        $ids = ShopAccount::query()
            ->forAtelier($atelierId)
            ->active()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        if ($ids === []) {
            return 0.0;
        }

        return round(array_sum(self::balances($atelierId, $ids)), 2);
    }

    public static function balanceFor(ShopAccount $account): float
    {
        $balances = self::balances((int) $account->atelier_id, [(int) $account->id]);

        return (float) ($balances[(int) $account->id] ?? 0);
    }

    /**
     * موجودی قابل برداشت. اگر سند پرداخت‌شده همین حساب را ignore کنیم، مبلغش به موجودی برمی‌گردد.
     */
    public static function availableBalance(ShopAccount $account, $ignorePaidDocument = null): float
    {
        $available = self::balanceFor($account);
        if (! $ignorePaidDocument) {
            return $available;
        }

        $addBack = DocumentPaymentService::settledAmountOnAccount($ignorePaidDocument, (int) $account->id);

        return round($available + $addBack, 2);
    }

    /**
     * واریزهای تطبیق روزانه (با تکمیل از ستون‌های قدیمی deposit_account_1/2).
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function depositTotals(int $atelierId, array $accountIds): array
    {
        $totals = [];

        if (Schema::hasTable('daily_shop_reconciliation_account_deposits')) {
            $totals = DailyShopReconciliationAccountDeposit::query()
                ->whereIn('shop_account_id', $accountIds)
                ->whereHas('shopAccount', fn ($q) => $q->where('atelier_id', $atelierId))
                ->selectRaw('shop_account_id, SUM(amount) as total')
                ->groupBy('shop_account_id')
                ->pluck('total', 'shop_account_id')
                ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
                ->all();
        }

        if (! Schema::hasTable('daily_shop_reconciliations') || ! Schema::hasTable('shop_accounts')) {
            return $totals;
        }

        // روزهایی که هنوز ردیف جدید ندارند از ستون‌های قدیمی خوانده می‌شوند
        $legacyAccounts = ShopAccount::query()
            ->forAtelier($atelierId)
            ->whereIn('id', $accountIds)
            ->whereIn('legacy_slot', [ShopAccount::LEGACY_ACCOUNT_1, ShopAccount::LEGACY_ACCOUNT_2])
            ->get();

        foreach ($legacyAccounts as $account) {
            $column = $account->legacy_slot === ShopAccount::LEGACY_ACCOUNT_1
                ? 'deposit_account_1'
                : 'deposit_account_2';

            $legacySum = (float) DB::table('daily_shop_reconciliations as r')
                ->where('r.atelier_id', $atelierId)
                ->whereNotExists(function ($sub) use ($account) {
                    $sub->select(DB::raw(1))
                        ->from('daily_shop_reconciliation_account_deposits as d')
                        ->whereColumn('d.reconciliation_id', 'r.id')
                        ->where('d.shop_account_id', $account->id)
                        ->where('d.amount', '>', 0);
                })
                ->sum("r.{$column}");

            if ($legacySum > 0) {
                $totals[(int) $account->id] = round(($totals[(int) $account->id] ?? 0) + $legacySum, 2);
            }
        }

        return $totals;
    }

    /**
     * @param  array<int>  $accountIds
     * @return array{0: array<int, float>, 1: array<int, float>}
     */
    protected static function transferTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('shop_account_transfers')) {
            return [[], []];
        }

        $in = ShopAccountTransfer::query()
            ->forAtelier($atelierId)
            ->whereIn('to_shop_account_id', $accountIds)
            ->selectRaw('to_shop_account_id as account_id, SUM(amount) as total')
            ->groupBy('to_shop_account_id')
            ->pluck('total', 'account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();

        $out = ShopAccountTransfer::query()
            ->forAtelier($atelierId)
            ->whereIn('from_shop_account_id', $accountIds)
            ->selectRaw('from_shop_account_id as account_id, SUM(amount) as total')
            ->groupBy('from_shop_account_id')
            ->pluck('total', 'account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();

        return [$in, $out];
    }

    /**
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function spendingTotals(string $table, int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shop_account_id')) {
            return [];
        }

        $model = $table === 'expenses' ? Expense::class : Invoice::class;
        $fk = $table === 'expenses' ? 'expense_id' : 'invoice_id';

        $legacyQuery = $model::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('shop_account_id', $accountIds)
            ->when(
                Schema::hasColumn($table, 'payment_status'),
                function ($q) {
                    $q->where('payment_status', 'paid');
                }
            );

        if (Schema::hasTable('document_payments')) {
            $legacyQuery->whereNotIn('id', function ($q) use ($fk) {
                $q->select($fk)->from('document_payments')->whereNotNull($fk);
            });
        }

        $totals = $legacyQuery
            ->selectRaw('shop_account_id, SUM(amount) as total')
            ->groupBy('shop_account_id')
            ->pluck('total', 'shop_account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();

        if (Schema::hasTable('document_payments')) {
            $splitTotals = DocumentPayment::query()
                ->where('atelier_id', $atelierId)
                ->where('settled', true)
                ->whereIn('shop_account_id', $accountIds)
                ->whereNotNull($fk)
                ->selectRaw('shop_account_id, SUM(amount) as total')
                ->groupBy('shop_account_id')
                ->pluck('total', 'shop_account_id')
                ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
                ->all();
            foreach ($splitTotals as $id => $total) {
                $totals[$id] = round(($totals[$id] ?? 0) + $total, 2);
            }
        }

        return $totals;
    }

    /**
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function tradeTotals(int $atelierId, array $accountIds, string $type): array
    {
        if (! ManualTrade::tableReady() || ! Schema::hasColumn('manual_trades', 'shop_account_id')) {
            return [];
        }

        return ManualTrade::query()
            ->where('atelier_id', $atelierId)
            ->where('type', $type)
            ->whereIn('shop_account_id', $accountIds)
            ->selectRaw('shop_account_id, SUM(amount) as total')
            ->groupBy('shop_account_id')
            ->pluck('total', 'shop_account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();
    }

    /**
     * برداشت از حساب برای برگشت مبلغ کارتخوان به مشتری.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function saleReturnRefundTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('purchase_item_returns')
            || ! Schema::hasColumn('purchase_item_returns', 'shop_account_id')
        ) {
            return [];
        }

        $amountExpr = Schema::hasColumn('purchase_item_returns', 'card_refunded')
            ? 'SUM(COALESCE(card_refunded, 0))'
            : 'SUM(COALESCE(return_sale_total, 0))';

        $query = PurchaseItemReturn::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('shop_account_id', $accountIds)
            ->whereNotNull('shop_account_id');

        if (Schema::hasColumn('purchase_item_returns', 'card_refund_destination')) {
            $query->where('card_refund_destination', 'shop_account');
        }

        return $query
            ->selectRaw("shop_account_id, {$amountExpr} as total")
            ->groupBy('shop_account_id')
            ->pluck('total', 'shop_account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();
    }

    /**
     * برداشت تقسیم سود شرکا از حساب فروشگاه.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function partnerSettlementTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('shop_partner_settlements')
            || ! Schema::hasColumn('shop_partner_settlements', 'shop_account_id')
        ) {
            return [];
        }

        return ShopPartnerSettlement::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('shop_account_id', $accountIds)
            ->whereNotNull('shop_account_id')
            ->selectRaw('shop_account_id, SUM(COALESCE(total_distributed, 0)) as total')
            ->groupBy('shop_account_id')
            ->pluck('total', 'shop_account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();
    }

    /**
     * ورود پول افزایش سرمایه منهای برداشت کاهش سرمایه.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function partnerCapitalTotals(int $atelierId, array $accountIds): array
    {
        if (! ShopPartnerCapitalMovement::tableReady()) {
            return [];
        }

        $rows = ShopPartnerCapitalMovement::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('shop_account_id', $accountIds)
            ->get(['shop_account_id', 'direction', 'amount']);

        $totals = [];
        foreach ($rows as $row) {
            $id = (int) $row->shop_account_id;
            $amount = (float) $row->amount;
            $signed = $row->direction === ShopPartnerCapitalMovement::DIRECTION_IN ? $amount : -$amount;
            $totals[$id] = round(($totals[$id] ?? 0) + $signed, 2);
        }

        return $totals;
    }

    /**
     * اصلاح دستی مانده برای رساندن موجودی عملیاتی به رقم واقعی.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function adjustmentTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('shop_account_balance_adjustments')) {
            return [];
        }

        return ShopAccountBalanceAdjustment::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('shop_account_id', $accountIds)
            ->selectRaw('shop_account_id, SUM(amount) as total')
            ->groupBy('shop_account_id')
            ->pluck('total', 'shop_account_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])
            ->all();
    }

    /**
     * وصول نسیهٔ قدیمی که مستقیم به حساب خورده (نه صندوق/کارتخوان).
     * وصول جدید فقط از واریز تطبیق به موجودی حساب می‌آید.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function debtCollectionTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'shop_account_id')
        ) {
            return [];
        }

        $nonTillIds = ShopAccount::query()
            ->forAtelier($atelierId)
            ->whereIn('id', $accountIds)
            ->get()
            ->filter(fn (ShopAccount $account) => ! $account->isTill())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($nonTillIds === []) {
            return [];
        }

        $payments = PurchaseDebtPayment::query()
            ->whereIn('shop_account_id', $nonTillIds)
            ->whereHas('purchase', fn ($q) => $q->where('atelier_id', $atelierId))
            ->get(['id', 'shop_account_id', 'card_amount', 'cash_amount']);

        if ($payments->isEmpty()) {
            return [];
        }

        $directFilter = self::sourcesThatDebitedShopAccount(
            $atelierId,
            AccountingVoucher::SOURCE_DEBT_PAYMENT,
            $payments->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $totals = [];
        foreach ($payments as $payment) {
            $sourceId = (int) $payment->id;
            $shopAccountId = (int) $payment->shop_account_id;
            if ($directFilter !== null && ! self::countsAsDirectShopCredit($directFilter, $sourceId, $shopAccountId)) {
                continue;
            }
            $amount = round((float) $payment->card_amount + (float) $payment->cash_amount, 2);
            if ($amount < 0.01) {
                continue;
            }
            $totals[$shopAccountId] = round(($totals[$shopAccountId] ?? 0) + $amount, 2);
        }

        return $totals;
    }

    /**
     * وصول چک دریافتی قدیمی که مستقیم به حساب خورده.
     *
     * @param  array<int>  $accountIds
     * @return array<int, float>
     */
    protected static function receivedChequeClearTotals(int $atelierId, array $accountIds): array
    {
        if (! Schema::hasTable('cheques') || ! Schema::hasColumn('cheques', 'shop_account_id')) {
            return [];
        }

        $nonTillIds = ShopAccount::query()
            ->forAtelier($atelierId)
            ->whereIn('id', $accountIds)
            ->get()
            ->filter(fn (ShopAccount $account) => ! $account->isTill())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($nonTillIds === []) {
            return [];
        }

        $cheques = Cheque::query()
            ->where('atelier_id', $atelierId)
            ->where('type', Cheque::TYPE_RECEIVED)
            ->where('status', Cheque::STATUS_CLEARED)
            ->whereIn('shop_account_id', $nonTillIds)
            ->get(['id', 'shop_account_id', 'amount']);

        if ($cheques->isEmpty()) {
            return [];
        }

        $directFilter = self::sourcesThatDebitedShopAccount(
            $atelierId,
            AccountingVoucher::SOURCE_CHEQUE_CLEAR,
            $cheques->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        $totals = [];
        foreach ($cheques as $cheque) {
            $sourceId = (int) $cheque->id;
            $shopAccountId = (int) $cheque->shop_account_id;
            if ($directFilter !== null && ! self::countsAsDirectShopCredit($directFilter, $sourceId, $shopAccountId)) {
                continue;
            }
            $amount = round((float) $cheque->amount, 2);
            if ($amount < 0.01) {
                continue;
            }
            $totals[$shopAccountId] = round(($totals[$shopAccountId] ?? 0) + $amount, 2);
        }

        return $totals;
    }

    /**
     * @param  array{with_voucher: array<int, true>, shop_debits: array<int, array<int, true>>}  $filter
     */
    public static function countsAsDirectShopCredit(array $filter, int $sourceId, int $shopAccountId): bool
    {
        // بدون سند حسابداری: مثل قبل در موجودی حساب می‌ماند
        if (! isset($filter['with_voucher'][$sourceId])) {
            return true;
        }

        // سند قدیمی که مستقیم همان حساب را بدهکار کرده
        return (bool) ($filter['shop_debits'][$sourceId][$shopAccountId] ?? false);
    }

    /**
     * null یعنی جدول اسناد نیست → رفتار قدیمی (همه را در موجودی حساب کن).
     *
     * @param  array<int>  $sourceIds
     * @return array{with_voucher: array<int, true>, shop_debits: array<int, array<int, true>>}|null
     */
    public static function sourcesThatDebitedShopAccount(
        int $atelierId,
        string $sourceType,
        array $sourceIds
    ): ?array {
        if ($sourceIds === [] || ! AccountingVoucher::tablesReady()) {
            return null;
        }

        $vouchers = AccountingVoucher::query()
            ->forAtelier($atelierId)
            ->posted()
            ->where('source_type', $sourceType)
            ->whereIn('source_id', $sourceIds)
            ->with(['lines.account:id,linked_type,linked_id'])
            ->get(['id', 'source_id']);

        $withVoucher = [];
        $shopDebits = [];
        foreach ($vouchers as $voucher) {
            $sourceId = (int) $voucher->source_id;
            $withVoucher[$sourceId] = true;
            foreach ($voucher->lines as $line) {
                if ((float) $line->debit < 0.01) {
                    continue;
                }
                $account = $line->account;
                if (
                    $account
                    && $account->linked_type === AccountingAccount::LINK_SHOP_ACCOUNT
                    && (int) $account->linked_id > 0
                ) {
                    $shopDebits[$sourceId][(int) $account->linked_id] = true;
                }
            }
        }

        return [
            'with_voucher' => $withVoucher,
            'shop_debits' => $shopDebits,
        ];
    }
}
