<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\Cheque;
use App\Models\DocumentPayment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\ShopAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use RuntimeException;

class DocumentPaymentService
{
    public const METHOD_ACCOUNT = 'account';

    public const METHOD_CHEQUE = 'cheque';

    public const METHOD_CREDIT = 'credit';

    public const METHOD_ADVANCE = 'advance';

    public const METHOD_MIXED = 'mixed';

    public const STATUS_PAID = 'paid';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PARTIAL = 'partial';

    public static function methods(): array
    {
        return [self::METHOD_ACCOUNT, self::METHOD_CHEQUE, self::METHOD_CREDIT, self::METHOD_ADVANCE, self::METHOD_MIXED];
    }

    public static function supportsSplits(): bool
    {
        return Schema::hasTable('document_payments');
    }

    /**
     * @return array<string, string>
     */
    public static function requestRules(): array
    {
        $chequeShape = [
            'cheque' => 'nullable|array',
            'cheque.cheque_number' => 'nullable|string|max:64',
            'cheque.cheque_book_leaf_id' => 'nullable|integer',
            'cheque.bank_name' => 'nullable|string|max:255',
            'cheque.payee' => 'nullable|string|max:255',
            'cheque.title' => 'nullable|string|max:255',
            'cheque.note' => 'nullable|string',
            'cheque.due_date' => 'required_with:cheque|array',
            'cheque.due_date.year' => 'required_with:cheque.due_date|integer',
            'cheque.due_date.month' => 'required_with:cheque.due_date|integer|min:1|max:12',
            'cheque.due_date.day' => 'required_with:cheque.due_date|integer|min:1|max:31',
            'cheque.issue_date' => 'nullable|array',
            'cheque.issue_date.year' => 'required_with:cheque.issue_date|integer',
            'cheque.issue_date.month' => 'required_with:cheque.issue_date|integer|min:1|max:12',
            'cheque.issue_date.day' => 'required_with:cheque.issue_date|integer|min:1|max:31',
        ];

        return array_merge([
            'settle_delta' => 'nullable|boolean',
            'payment_method' => 'nullable|string|max:32',
            'cheque_id' => 'nullable|integer',
            'payments' => 'nullable|array',
            'payments.*.method' => 'required_with:payments|string|max:32',
            'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            'payments.*.shop_account_id' => 'nullable|integer',
            'payments.*.cheque_id' => 'nullable|integer',
            'payments.*.cheque' => 'nullable|array',
            'payments.*.cheque.cheque_number' => 'nullable|string|max:64',
            'payments.*.cheque.cheque_book_leaf_id' => 'nullable|integer',
            'payments.*.cheque.bank_name' => 'nullable|string|max:255',
            'payments.*.cheque.payee' => 'nullable|string|max:255',
            'payments.*.cheque.title' => 'nullable|string|max:255',
            'payments.*.cheque.note' => 'nullable|string',
            'payments.*.cheque.due_date' => 'required_with:payments.*.cheque|array',
            'payments.*.cheque.due_date.year' => 'required_with:payments.*.cheque.due_date|integer',
            'payments.*.cheque.due_date.month' => 'required_with:payments.*.cheque.due_date|integer|min:1|max:12',
            'payments.*.cheque.due_date.day' => 'required_with:payments.*.cheque.due_date|integer|min:1|max:31',
            'payments.*.cheque.issue_date' => 'nullable|array',
            'payments.*.cheque.type' => 'nullable|string|max:32',
            'cash_amount' => 'nullable|numeric|min:0',
            'cheque_amount' => 'nullable|numeric|min:0',
            'credit_amount' => 'nullable|numeric|min:0',
        ], $chequeShape);
    }

    public static function supports(Model $model): bool
    {
        return Schema::hasTable($model->getTable())
            && Schema::hasColumn($model->getTable(), 'payment_status');
    }

    public static function isPaid(Model $model): bool
    {
        if (! self::supports($model)) {
            return $model->shop_account_id !== null;
        }

        return ($model->payment_status ?? self::STATUS_PAID) === self::STATUS_PAID;
    }

    public static function methodLabel(string $method): string
    {
        return DocumentPayment::labelFor($method);
    }

    public static function statusLabel(?string $status): string
    {
        if ($status === self::STATUS_UNPAID) {
            return 'پرداخت‌نشده';
        }
        if ($status === self::STATUS_PARTIAL) {
            return 'بخشی پرداخت‌شده';
        }

        return 'پرداخت‌شده';
    }

    public static function mixedLabelFromMethods(array $methods): string
    {
        $unique = [];
        foreach ($methods as $method) {
            $normalized = self::normalizeMethod((string) $method);
            if ($normalized && ! in_array($normalized, $unique, true)) {
                $unique[] = $normalized;
            }
        }
        if ($unique === []) {
            return 'نقد';
        }
        if (count($unique) === 1) {
            return self::methodLabel($unique[0]);
        }

        return 'ترکیبی ('.implode(' + ', array_map([self::class, 'methodLabel'], $unique)).')';
    }

    public static function normalizeMethod($raw): ?string
    {
        $value = trim(mb_strtolower((string) $raw));
        if ($value === '') {
            return null;
        }
        if (in_array($value, ['account', 'cash', 'نقد', 'نقدی', 'از حساب'], true)) {
            return self::METHOD_ACCOUNT;
        }
        if (in_array($value, ['cheque', 'check', 'چک', 'چکی'], true)) {
            return self::METHOD_CHEQUE;
        }
        if (in_array($value, ['credit', 'نسیه', 'نسيه'], true)) {
            return self::METHOD_CREDIT;
        }
        if (in_array($value, ['advance', 'پیش‌پرداخت', 'پيش پرداخت', 'اعتبار ظهرنویسی'], true)) {
            return self::METHOD_ADVANCE;
        }
        if (in_array($value, ['mixed', 'ترکیبی', 'تركيبي'], true)) {
            return self::METHOD_MIXED;
        }

        return null;
    }

    /**
     * فیلدهای پرداخت برای ثبت هزینه/فاکتور.
     *
     * @return array<string, mixed>
     */
    public static function resolveOnCreate(int $atelierId, array $fields, float $amount, string $table = 'expenses'): array
    {
        $amount = round($amount, 2);

        if (! Schema::hasColumn($table, 'payment_status')) {
            $shopAccountId = $fields['shop_account_id'] ?? null;
            if ($shopAccountId) {
                self::assertCanDebit($atelierId, (int) $shopAccountId, $amount);
            }

            return [
                'shop_account_id' => $shopAccountId ? (int) $shopAccountId : null,
            ];
        }

        $splits = self::splitsFromFields($fields, $amount);
        self::assertAccountSplits($atelierId, $splits);

        return self::summaryFromSplits($splits);
    }

    /**
     * @param  array<int, array<string, mixed>>  $splits
     * @return array<string, mixed>
     */
    public static function summaryFromSplits(array $splits): array
    {
        $methods = [];
        $accountId = null;
        $unsettled = 0.0;
        foreach ($splits as $split) {
            $methods[] = $split['method'];
            if ($split['method'] === self::METHOD_ACCOUNT && ! $accountId && ! empty($split['shop_account_id'])) {
                $accountId = (int) $split['shop_account_id'];
            }
            if (empty($split['settled'])) {
                $unsettled += (float) $split['amount'];
            }
        }
        $unique = array_values(array_unique($methods));
        $total = 0.0;
        foreach ($splits as $split) {
            $total += (float) $split['amount'];
        }
        $unsettled = round($unsettled, 2);
        $total = round($total, 2);

        if ($unsettled <= 0.001) {
            $status = self::STATUS_PAID;
        } elseif (abs($unsettled - $total) <= 0.001) {
            $status = self::STATUS_UNPAID;
        } else {
            $status = self::STATUS_PARTIAL;
        }

        return [
            'payment_method' => count($unique) === 1 ? $unique[0] : self::METHOD_MIXED,
            'payment_status' => $status,
            'paid_at' => $status === self::STATUS_PAID ? now() : null,
            'shop_account_id' => $accountId,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function splitsFromFields(array $fields, float $amount, ?Model $model = null): array
    {
        $amount = round($amount, 2);
        $rows = [];

        if (! empty($fields['payments']) && is_array($fields['payments'])) {
            foreach (array_values($fields['payments']) as $index => $row) {
                if (! is_array($row)) {
                    throw new RuntimeException('فرمت پرداخت‌ها نامعتبر است.');
                }
                $rows[] = self::normalizeSplitRow($row, $index, $fields);
            }
        } elseif (self::hasConvenienceAmounts($fields)) {
            $cash = round((float) ($fields['cash_amount'] ?? 0), 2);
            $cheque = round((float) ($fields['cheque_amount'] ?? 0), 2);
            $credit = round((float) ($fields['credit_amount'] ?? 0), 2);
            if ($cash > 0) {
                $rows[] = self::normalizeSplitRow([
                    'method' => self::METHOD_ACCOUNT,
                    'amount' => $cash,
                    'shop_account_id' => $fields['shop_account_id'] ?? null,
                ], 0, $fields);
            }
            if ($cheque > 0) {
                $rows[] = self::normalizeSplitRow([
                    'method' => self::METHOD_CHEQUE,
                    'amount' => $cheque,
                    'cheque_id' => $fields['cheque_id'] ?? null,
                    'cheque' => $fields['cheque'] ?? null,
                    'shop_account_id' => $fields['shop_account_id'] ?? null,
                ], count($rows), $fields);
            }
            if ($credit > 0) {
                $rows[] = self::normalizeSplitRow([
                    'method' => self::METHOD_CREDIT,
                    'amount' => $credit,
                ], count($rows), $fields);
            }
        } else {
            $method = self::normalizeMethod($fields['payment_method'] ?? null);
            $shopAccountId = $fields['shop_account_id'] ?? ($model->shop_account_id ?? null);
            if ($method === null || $method === self::METHOD_MIXED) {
                $method = $shopAccountId ? self::METHOD_ACCOUNT : self::METHOD_CREDIT;
            }
            $rows[] = self::normalizeSplitRow([
                'method' => $method,
                'amount' => $amount,
                'shop_account_id' => $shopAccountId,
                'cheque_id' => $fields['cheque_id'] ?? null,
                'cheque' => $fields['cheque'] ?? null,
            ], 0, $fields);
        }

        if ($rows === []) {
            throw new RuntimeException('حداقل یک روش پرداخت با مبلغ مشخص لازم است.');
        }

        $sum = 0.0;
        foreach ($rows as $row) {
            $sum += (float) $row['amount'];
        }
        if (abs(round($sum, 2) - $amount) > 0.01) {
            throw new RuntimeException(
                'جمع مبالغ پرداخت ('.number_format(round($sum, 2)).') باید برابر مبلغ سند ('.number_format($amount).') باشد.'
            );
        }

        return $rows;
    }

    public static function hasConvenienceAmounts(array $fields): bool
    {
        foreach (['cash_amount', 'cheque_amount', 'credit_amount'] as $key) {
            if (isset($fields[$key]) && $fields[$key] !== '' && $fields[$key] !== null) {
                return true;
            }
        }

        return false;
    }

    public static function requestHasPaymentSplits($request): bool
    {
        if (! $request) {
            return false;
        }

        // پرداخت ساده (فقط payment_method=account/credit بدون payments/cash_amount)
        // هم باید جایگزین ردیف‌های قبلی شود؛ وگرنه هزینهٔ ترکیبی/نسیه بعد از ویرایش عوض نمی‌شود.
        return $request->exists('payments')
            || $request->exists('cash_amount')
            || $request->exists('cheque_amount')
            || $request->exists('credit_amount')
            || $request->filled('payment_method');
    }

    /**
     * ویرایش سند: فقط وقتی سهم پرداخت عوض شده ردیف‌ها را از نو بنویس.
     * ارسال دوبارهٔ همان روش پرداخت، بعد از تغییر مبلغ، نباید کل مانده را نقدِ پرداخت‌شده حساب کند.
     */
    public static function requestReplacesSplits($request, Model $model): bool
    {
        if (! $request) {
            return false;
        }
        if (
            $request->exists('payments')
            || $request->exists('cash_amount')
            || $request->exists('cheque_amount')
            || $request->exists('credit_amount')
        ) {
            return true;
        }
        if (! $request->filled('payment_method')) {
            return false;
        }

        $incoming = self::normalizeMethod($request->input('payment_method'));
        $current = self::normalizeMethod($model->payment_method ?? null);

        return $incoming !== null && $incoming !== $current;
    }

    public static function requestSettlesPayableDelta($request): bool
    {
        return $request && $request->boolean('settle_delta');
    }

    /**
     * افزایش مبلغ فاکتور: پرداخت‌های قبلی می‌مانند و فقط مانده با روش اعلام‌شده ثبت می‌شود.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function appendPayableIncrease(Model $model, array $fields, float $delta, string $userName): void
    {
        $delta = round($delta, 2);
        if ($delta < 0.01) {
            return;
        }
        if (! self::supportsSplits()) {
            throw new RuntimeException('ثبت پرداخت مانده در این نسخه فعال نیست.');
        }

        self::ensureLegacySplit($model);
        $model->unsetRelation('payments');
        $splits = self::splitsFromFields($fields, $delta, $model);
        self::assertAccountSplits((int) $model->atelier_id, $splits, $model);

        $sort = (int) $model->payments()->max('sort_order');
        foreach ($splits as $split) {
            $sort++;
            $chequeId = $split['cheque_id'] ?? null;
            if ($split['method'] === self::METHOD_CHEQUE) {
                if (! empty($split['cheque_id'])) {
                    $cheque = self::linkExistingCheque($model, (int) $split['cheque_id'], (float) $split['amount']);
                    if (! empty($split['cheque']) && is_array($split['cheque'])) {
                        self::applyIssuedChequeEdits($cheque, $split['cheque']);
                    }
                } else {
                    $chequePayload = $split['cheque'] ?? [];
                    $chequePayload['due_date'] = self::parseJalaliDate($chequePayload['due_date'] ?? null);
                    $chequePayload['issue_date'] = self::parseJalaliDate($chequePayload['issue_date'] ?? null);
                    if (empty($chequePayload['due_date'])) {
                        throw new RuntimeException('تاریخ سررسید چک الزامی است.');
                    }
                    $cheque = self::attachIssuedCheque($model, $chequePayload, $userName, (float) $split['amount']);
                    if (! empty($split['shop_account_id']) && ! $cheque->shop_account_id) {
                        $cheque->update(['shop_account_id' => $split['shop_account_id']]);
                    }
                }
                $chequeId = $cheque->id;
            }

            DocumentPayment::create([
                'atelier_id' => (int) $model->atelier_id,
                'invoice_id' => $model instanceof Invoice ? $model->id : null,
                'expense_id' => $model instanceof Expense ? $model->id : null,
                'method' => $split['method'],
                'amount' => $split['amount'],
                'shop_account_id' => $split['shop_account_id'],
                'cheque_id' => $chequeId,
                'settled' => (bool) $split['settled'],
                'sort_order' => $sort,
            ]);
        }

        $model->unsetRelation('payments');
        self::refreshDocumentSummary($model);
    }

    /**
     * کاهش مبلغ فاکتور: اول نسیه اصلاح می‌شود، بعد مبلغ از حساب پرداخت‌شده برمی‌گردد،
     * و اگر هنوز لازم باشد چک صادرهٔ پاس‌نشده کم می‌شود.
     */
    public static function reducePayableToDocumentAmount(Model $model): void
    {
        if (! self::supportsSplits() || ! ($model instanceof Invoice || $model instanceof Expense)) {
            return;
        }

        self::ensureLegacySplit($model);
        $model->unsetRelation('payments');
        $payable = self::documentPayableAmount($model);
        $sum = round((float) $model->payments()->sum('amount'), 2);
        $need = round($sum - $payable, 2);
        if ($need < 0.01) {
            self::refreshDocumentSummary($model);

            return;
        }

        $need = self::reducePaymentRows(
            $model->payments()
                ->where('method', self::METHOD_CREDIT)
                ->where('settled', false)
                ->orderByDesc('sort_order')
                ->orderByDesc('id')
                ->get(),
            $need
        );

        if ($need > 0.001) {
            $cashRows = $model->payments()
                ->where('settled', true)
                ->whereNotNull('shop_account_id')
                ->whereIn('method', [self::METHOD_ACCOUNT, self::METHOD_CREDIT])
                ->orderByDesc('sort_order')
                ->orderByDesc('id')
                ->get();
            $need = self::reducePaymentRows($cashRows, $need);
        }

        if ($need > 0.001) {
            $need = self::reducePendingChequeRows($model, $need);
        }

        if ($need > 0.001) {
            throw new RuntimeException('کاهش مبلغ از پرداخت‌های قابل اصلاح بیشتر است. چک پاس‌شده یا پیش‌پرداخت را جداگانه اصلاح کنید.');
        }

        $model->unsetRelation('payments');
        self::refreshDocumentSummary($model);
    }

    protected static function reducePendingChequeRows(Model $model, float $need): float
    {
        $rows = $model->payments()
            ->with('cheque')
            ->where('method', self::METHOD_CHEQUE)
            ->where('settled', false)
            ->orderByDesc('sort_order')
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            if ($need <= 0.001) {
                break;
            }
            $cheque = $row->cheque;
            if (! $cheque || $cheque->status !== Cheque::STATUS_PENDING) {
                continue;
            }
            $rowAmount = round((float) $row->amount, 2);
            if ($rowAmount <= 0.001) {
                continue;
            }
            if ($rowAmount - $need <= 0.001) {
                $need = round($need - $rowAmount, 2);
                $cheque->update([
                    'status' => Cheque::STATUS_CANCELLED,
                    'invoice_id' => $model instanceof Invoice ? null : $cheque->invoice_id,
                    'expense_id' => $model instanceof Expense ? null : $cheque->expense_id,
                ]);
                $row->delete();
            } else {
                $next = round($rowAmount - $need, 2);
                $row->update(['amount' => $next]);
                $cheque->update(['amount' => $next]);
                $need = 0;
            }
        }

        return round(max(0, $need), 2);
    }

    public static function syncSettledAccount(Model $model, $accountId): void
    {
        $accountId = (int) $accountId;
        if ($accountId <= 0 || ! self::supportsSplits() || ! $model->payments()->exists()) {
            return;
        }

        $model->payments()
            ->where('method', self::METHOD_ACCOUNT)
            ->where('settled', true)
            ->update(['shop_account_id' => $accountId]);

        if (Schema::hasColumn($model->getTable(), 'shop_account_id')) {
            $model->update(['shop_account_id' => $accountId]);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    protected static function normalizeSplitRow(array $row, int $index, array $fallback): array
    {
        $method = self::normalizeMethod($row['method'] ?? null);
        if (! $method || $method === self::METHOD_MIXED) {
            throw new RuntimeException('روش پرداخت باید نقد، چک یا نسیه باشد.');
        }
        $amount = round((float) ($row['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new RuntimeException('مبلغ هر پرداخت باید بیشتر از صفر باشد.');
        }

        $shopAccountId = $row['shop_account_id'] ?? null;
        $chequeId = $row['cheque_id'] ?? null;
        $cheque = $row['cheque'] ?? null;
        $settled = false;

        if ($method === self::METHOD_ACCOUNT) {
            if (! $shopAccountId) {
                $shopAccountId = $fallback['shop_account_id'] ?? null;
            }
            if (! $shopAccountId) {
                throw new RuntimeException('برای پرداخت نقد باید حساب را انتخاب کنید.');
            }
            $settled = true;
        }

        if ($method === self::METHOD_CHEQUE) {
            if (! $chequeId && (! is_array($cheque) || $cheque === [])) {
                $chequeId = $fallback['cheque_id'] ?? null;
                $cheque = $cheque ?: ($fallback['cheque'] ?? null);
            }
            if (! $chequeId && (! is_array($cheque) || $cheque === [])) {
                throw new RuntimeException('برای پرداخت چکی مشخصات چک یا شناسه چک لازم است.');
            }
            if (! $shopAccountId) {
                $shopAccountId = $fallback['shop_account_id'] ?? null;
            }
        }

        return [
            'method' => $method,
            'amount' => $amount,
            'shop_account_id' => $shopAccountId ? (int) $shopAccountId : null,
            'cheque_id' => $chequeId ? (int) $chequeId : null,
            'cheque' => is_array($cheque) ? $cheque : null,
            'settled' => $settled,
            'sort_order' => $index,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $splits
     */
    public static function assertAccountSplits(int $atelierId, array $splits, ?Model $ignore = null): void
    {
        $byAccount = [];
        foreach ($splits as $split) {
            if ($split['method'] !== self::METHOD_ACCOUNT || empty($split['shop_account_id'])) {
                continue;
            }
            $id = (int) $split['shop_account_id'];
            $byAccount[$id] = ($byAccount[$id] ?? 0) + (float) $split['amount'];
        }
        foreach ($byAccount as $accountId => $sum) {
            self::assertCanDebit($atelierId, $accountId, round($sum, 2), $ignore);
        }
    }

    public static function unsetPaymentRequestFields(array &$fields): void
    {
        unset(
            $fields['cheque'],
            $fields['cheque_id'],
            $fields['payment_method'],
            $fields['payments'],
            $fields['cash_amount'],
            $fields['cheque_amount'],
            $fields['credit_amount']
        );
    }

    public static function settle(
        Model $model,
        int $shopAccountId,
        ?float $amount = null,
        bool $postAccounting = true,
        ?string $settlementBatchId = null
    ): Model {
        if (! $model instanceof Expense && ! $model instanceof Invoice) {
            throw new RuntimeException('این سند قابل تسویه از حساب نیست.');
        }

        self::alignSplitsToDocumentAmount($model);

        $atelierId = (int) $model->atelier_id;
        $toPost = [];
        $batchId = self::normalizeSettlementBatchId($settlementBatchId);

        if (self::supportsSplits() && $model->payments()->exists()) {
            $creditQuery = $model->payments()->where('method', self::METHOD_CREDIT)->where('settled', false);
            $remaining = round((float) (clone $creditQuery)->sum('amount'), 2);
            if ($remaining <= 0.001) {
                throw new RuntimeException('بدهی نسیه برای این سند باقی نمانده است.');
            }
            $pay = $amount === null ? $remaining : round((float) $amount, 2);
            if ($pay <= 0 || $pay - $remaining > 0.001) {
                throw new RuntimeException('مبلغ تسویه نامعتبر است. باقی‌مانده نسیه: '.number_format($remaining));
            }
            self::assertCanDebit($atelierId, $shopAccountId, $pay, $model);

            $left = $pay;
            foreach ($creditQuery->orderBy('sort_order')->orderBy('id')->get() as $row) {
                if ($left <= 0.001) {
                    break;
                }
                $rowAmount = round((float) $row->amount, 2);
                if ($rowAmount - $left <= 0.001) {
                    $row->update(self::withSettlementBatch([
                        'settled' => true,
                        'shop_account_id' => $shopAccountId,
                    ], $batchId));
                    $toPost[] = (int) $row->id;
                    $left = round($left - $rowAmount, 2);
                } else {
                    $row->update(['amount' => round($rowAmount - $left, 2)]);
                    $created = DocumentPayment::create(self::withSettlementBatch([
                        'atelier_id' => $atelierId,
                        'invoice_id' => $model instanceof Invoice ? $model->id : null,
                        'expense_id' => $model instanceof Expense ? $model->id : null,
                        'method' => self::METHOD_ACCOUNT,
                        'amount' => $left,
                        'shop_account_id' => $shopAccountId,
                        'settled' => true,
                        'sort_order' => (int) $model->payments()->max('sort_order') + 1,
                    ], $batchId));
                    $toPost[] = (int) $created->id;
                    $left = 0;
                }
            }
            self::refreshDocumentSummary($model);
            $fresh = $model->fresh();
            if ($postAccounting) {
                self::postSettledPayments($toPost, $fresh);
            }

            return $fresh;
        }

        if (self::supports($model) && self::isPaid($model) && $model->shop_account_id) {
            throw new RuntimeException('این سند قبلاً از حساب پرداخت شده است.');
        }

        self::assertCanDebit($atelierId, $shopAccountId, self::documentPayableAmount($model), $model);

        $payload = [
            'shop_account_id' => $shopAccountId,
        ];
        if (self::supports($model)) {
            $payload['payment_status'] = self::STATUS_PAID;
            $payload['paid_at'] = now();
            if (! $model->payment_method || $model->payment_method === self::METHOD_ACCOUNT) {
                $payload['payment_method'] = $model->payment_method ?: self::METHOD_ACCOUNT;
            }
        }
        $model->update($payload);
        if (self::supportsSplits()) {
            self::ensureLegacySplit($model);
            $legacy = $model->payments()->orderByDesc('id')->first();
            if ($legacy) {
                if ($batchId) {
                    $legacy->update(self::withSettlementBatch([], $batchId));
                }
                $toPost[] = (int) $legacy->id;
            }
        }
        $fresh = $model->fresh();
        if ($postAccounting) {
            self::postSettledPayments($toPost, $fresh);
        }

        return $fresh;
    }

    protected static function normalizeSettlementBatchId(?string $settlementBatchId): ?string
    {
        $batchId = trim((string) $settlementBatchId);
        if ($batchId === '' || ! Schema::hasColumn('document_payments', 'settlement_batch_id')) {
            return null;
        }

        return mb_substr($batchId, 0, 36);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected static function withSettlementBatch(array $fields, ?string $batchId): array
    {
        if ($batchId) {
            $fields['settlement_batch_id'] = $batchId;
        }

        return $fields;
    }

    /**
     * برگشت یک تسویه (نسیه → پرداخت از حساب) که اشتباه ثبت شده است.
     * سند حسابداری تسویه برگشت می‌خورد، مبلغ به نسیهٔ باقی‌مانده سند برمی‌گردد
     * و موجودی حساب فروشگاه (که از ردیف‌های تسویه‌شده محاسبه می‌شود) اصلاح می‌شود.
     */
    public static function unsettle(DocumentPayment $payment): Model
    {
        if (! self::supportsSplits()) {
            throw new RuntimeException('برگشت تسویه در این نسخه فعال نیست.');
        }

        return DB::transaction(function () use ($payment) {
            /** @var DocumentPayment|null $locked */
            $locked = DocumentPayment::query()->where('id', $payment->id)->lockForUpdate()->first();
            if (! $locked || ! $locked->settled) {
                throw new RuntimeException('این پرداخت تسویه‌شده نیست و قابل برگشت نیست.');
            }
            if (! in_array($locked->method, [self::METHOD_CREDIT, self::METHOD_ACCOUNT], true)) {
                throw new RuntimeException('فقط تسویهٔ نسیه از حساب قابل برگشت است.');
            }

            $document = $locked->invoice_id
                ? Invoice::query()->find($locked->invoice_id)
                : Expense::query()->find($locked->expense_id);
            if (! $document) {
                throw new RuntimeException('سند مربوط به این تسویه یافت نشد.');
            }

            $atelierId = (int) $locked->atelier_id;
            $voucher = AccountingVoucherService::findPosted(
                $atelierId,
                AccountingVoucher::SOURCE_DOCUMENT_PAYMENT,
                (int) $locked->id
            );
            if (! $voucher) {
                throw new RuntimeException('برای این پرداخت سند تسویهٔ فعال ثبت نشده است؛ فقط تسویه‌های نسیه قابل برگشت‌اند.');
            }

            // اگر دورهٔ مالی بسته باشد همین‌جا خطا می‌دهد و چیزی تغییر نمی‌کند.
            AccountingVoucherService::reverse($voucher, 'برگشت تسویه نسیه سند #'.(int) $document->id);

            if ($locked->method === self::METHOD_CREDIT) {
                $locked->update([
                    'settled' => false,
                    'shop_account_id' => null,
                ]);
            } else {
                // ردیفی که هنگام تسویهٔ بخشی ساخته شده: مبلغ به نسیهٔ باز برمی‌گردد.
                $open = $document->payments()
                    ->where('method', self::METHOD_CREDIT)
                    ->where('settled', false)
                    ->where('id', '!=', $locked->id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();
                if ($open) {
                    $open->update(['amount' => round((float) $open->amount + (float) $locked->amount, 2)]);
                    $locked->delete();
                } else {
                    $locked->update([
                        'method' => self::METHOD_CREDIT,
                        'settled' => false,
                        'shop_account_id' => null,
                    ]);
                }
            }

            $document->unsetRelation('payments');
            self::refreshDocumentSummary($document);

            return $document->fresh();
        });
    }

    /**
     * @param  array<int, int>  $paymentIds
     */
    protected static function postSettledPayments(array $paymentIds, Model $document): void
    {
        foreach (array_unique($paymentIds) as $id) {
            if ($id <= 0) {
                continue;
            }
            $payment = DocumentPayment::query()->find($id);
            if ($payment) {
                AccountingDocumentPoster::postPaymentSettle($payment, $document);
            }
        }
    }

    /**
     * بعد از وصول چک: فقط سهم چک از حساب کسر می‌شود.
     */
    public static function trySettleAfterClear(Model $model, ?int $shopAccountId, ?int $chequeId = null): bool
    {
        if (! $shopAccountId) {
            return false;
        }

        if (self::supportsSplits() && $model->payments()->exists()) {
            $row = $model->payments()->where('method', self::METHOD_CHEQUE)->where('settled', false)
                ->when($chequeId, function ($q) use ($chequeId) {
                    $q->where('cheque_id', $chequeId);
                })
                ->orderBy('sort_order')
                ->first();
            if (! $row) {
                if (self::isPaid($model) && $model->shop_account_id) {
                    return true;
                }

                return false;
            }
            self::assertCanDebit((int) $model->atelier_id, $shopAccountId, (float) $row->amount, $model);
            $row->update([
                'settled' => true,
                'shop_account_id' => $shopAccountId,
            ]);
            self::refreshDocumentSummary($model);

            return true;
        }

        if (self::supports($model) && self::isPaid($model) && $model->shop_account_id) {
            return true;
        }

        self::settle($model, $shopAccountId, null, false);

        return true;
    }

    public static function unpayCheque(Model $model, int $chequeId): void
    {
        if (self::supportsSplits() && $model->payments()->where('cheque_id', $chequeId)->exists()) {
            $model->payments()->where('cheque_id', $chequeId)->update(['settled' => false]);
            self::refreshDocumentSummary($model);

            return;
        }

        self::unpay($model);
    }

    public static function unpay(Model $model): void
    {
        if (! self::supports($model)) {
            return;
        }

        $model->update([
            'payment_status' => self::STATUS_UNPAID,
            'paid_at' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function breakdown(Model $model): array
    {
        $empty = [
            'cash_amount' => 0.0,
            'cheque_amount' => 0.0,
            'credit_amount' => 0.0,
            'advance_amount' => 0.0,
            'remaining_credit' => 0.0,
            'methods' => [],
            'method_labels' => [],
            'payments' => [],
        ];
        if (! self::supportsSplits()) {
            $method = self::normalizeMethod($model->payment_method) ?: self::METHOD_ACCOUNT;
            $amount = self::documentPayableAmount($model);
            $empty['methods'] = [$method];
            $empty['method_labels'] = [self::methodLabel($method)];
            if ($method === self::METHOD_ACCOUNT) {
                $empty['cash_amount'] = $amount;
            } elseif ($method === self::METHOD_CHEQUE) {
                $empty['cheque_amount'] = $amount;
            } else {
                $empty['credit_amount'] = $amount;
                $empty['remaining_credit'] = ($model->payment_status ?? '') === self::STATUS_UNPAID ? $amount : 0.0;
            }

            return $empty;
        }

        $model->loadMissing('payments.cheque', 'payments.shopAccount');
        $cash = $cheque = $credit = $advance = $remaining = 0.0;
        $methods = [];
        foreach ($model->payments as $row) {
            $methods[] = $row->method;
            if ($row->method === self::METHOD_ACCOUNT) {
                $cash += (float) $row->amount;
            } elseif ($row->method === self::METHOD_CHEQUE) {
                $cheque += (float) $row->amount;
            } elseif ($row->method === self::METHOD_ADVANCE) {
                $advance += (float) $row->amount;
            } else {
                $credit += (float) $row->amount;
                if (! $row->settled) {
                    $remaining += (float) $row->amount;
                }
            }
        }

        return [
            'cash_amount' => round($cash, 2),
            'cheque_amount' => round($cheque, 2),
            'credit_amount' => round($credit, 2),
            'advance_amount' => round($advance, 2),
            'remaining_credit' => round($remaining, 2),
            'methods' => array_values(array_unique($methods)),
            'method_labels' => array_map([self::class, 'methodLabel'], array_values(array_unique($methods))),
            'payments' => $model->payments,
        ];
    }

    public static function refreshDocumentSummary(Model $model): void
    {
        if (! self::supportsSplits()) {
            return;
        }
        $model->unsetRelation('payments');
        $splits = $model->payments()->orderBy('sort_order')->orderBy('id')->get()->map(function (DocumentPayment $row) {
            return [
                'method' => $row->method,
                'amount' => (float) $row->amount,
                'shop_account_id' => $row->shop_account_id,
                'settled' => (bool) $row->settled,
            ];
        })->all();
        if ($splits === []) {
            return;
        }
        $summary = self::summaryFromSplits($splits);
        $payable = self::documentPayableAmount($model);
        $splitSum = 0.0;
        $settledSum = 0.0;
        $unsettled = 0.0;
        foreach ($splits as $split) {
            $splitSum += (float) $split['amount'];
            if (empty($split['settled'])) {
                $unsettled += (float) $split['amount'];
            } else {
                $settledSum += (float) $split['amount'];
            }
        }
        $splitSum = round($splitSum, 2);
        $settledSum = round($settledSum, 2);
        $unsettled = round($unsettled, 2);
        $gap = round($payable - $splitSum, 2);
        if ($gap > 0.01) {
            $unsettled = round($unsettled + $gap, 2);
        }

        if ($unsettled <= 0.001 && $gap >= -0.01) {
            $summary['payment_status'] = self::STATUS_PAID;
            $summary['paid_at'] = $model->paid_at ?: now();
        } elseif ($settledSum <= 0.001) {
            $summary['payment_status'] = self::STATUS_UNPAID;
            $summary['paid_at'] = null;
        } else {
            $summary['payment_status'] = self::STATUS_PARTIAL;
            $summary['paid_at'] = null;
        }

        $firstCheque = $model->payments()->whereNotNull('cheque_id')->orderBy('sort_order')->value('cheque_id');
        if (Schema::hasColumn($model->getTable(), 'cheque_id')) {
            $summary['cheque_id'] = $firstCheque;
        }
        $model->update($summary);
    }

    public static function assertSplitsMatchDocument(Model $model): void
    {
        if (! self::supportsSplits() || ! ($model instanceof Invoice || $model instanceof Expense)) {
            return;
        }
        if (! $model->payments()->exists()) {
            return;
        }

        $payable = self::documentPayableAmount($model);
        $sum = round((float) $model->payments()->sum('amount'), 2);
        if (abs($payable - $sum) > 0.01) {
            throw new RuntimeException(
                'جمع پرداخت‌ها ('.number_format($sum).') با مبلغ قابل پرداخت سند ('.number_format($payable).') یکی نیست.'
            );
        }

        self::refreshDocumentSummary($model);
    }

    public static function settledAmountOnAccount(Model $model, int $accountId): float
    {
        if (self::supportsSplits() && $model->payments()->exists()) {
            return round((float) $model->payments()
                ->where('settled', true)
                ->where('shop_account_id', $accountId)
                ->sum('amount'), 2);
        }

        $isPaid = ! Schema::hasColumn($model->getTable(), 'payment_status')
            || ($model->payment_status ?? self::STATUS_PAID) === self::STATUS_PAID;
        if ($isPaid && (int) $model->shop_account_id === $accountId) {
            return PurchaseVatService::payableAmount($model);
        }

        return 0.0;
    }

    public static function remainingCredit(Model $model): float
    {
        if (self::supportsSplits() && $model->payments()->exists()) {
            return round((float) $model->payments()
                ->where('method', self::METHOD_CREDIT)
                ->where('settled', false)
                ->sum('amount'), 2);
        }
        if (($model->payment_method ?? '') === self::METHOD_CREDIT && ($model->payment_status ?? '') === self::STATUS_UNPAID) {
            return PurchaseVatService::payableAmount($model);
        }

        return 0.0;
    }

    /**
     * وقتی مبلغ سند (مثلاً با افزودن ردیف/مواد) عوض می‌شود ولی سهم پرداخت‌ها همان مانده،
     * اختلاف را روی نسیهٔ باز می‌گذارد تا مانده نسیه با مبلغ فاکتور یکی شود.
     * حسابداری از قبل gap را به AP می‌زد؛ این متد ردیف document_payments را هم‌تراز می‌کند.
     */
    public static function alignSplitsToDocumentAmount(Model $model, bool $strict = false): void
    {
        if (! self::supportsSplits() || ! ($model instanceof Invoice || $model instanceof Expense)) {
            return;
        }
        if (! self::supports($model)) {
            return;
        }
        if (! $model->payments()->exists()) {
            return;
        }

        $amount = PurchaseVatService::payableAmount($model);
        $sum = round((float) $model->payments()->sum('amount'), 2);
        $delta = round($amount - $sum, 2);
        if (abs($delta) < 0.01) {
            self::refreshDocumentSummary($model);

            return;
        }

        if ($delta > 0) {
            $open = $model->payments()
                ->where('method', self::METHOD_CREDIT)
                ->where('settled', false)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();
            if ($open) {
                $open->update(['amount' => round((float) $open->amount + $delta, 2)]);
            } else {
                DocumentPayment::create([
                    'atelier_id' => (int) $model->atelier_id,
                    'invoice_id' => $model instanceof Invoice ? $model->id : null,
                    'expense_id' => $model instanceof Expense ? $model->id : null,
                    'method' => self::METHOD_CREDIT,
                    'amount' => $delta,
                    'shop_account_id' => null,
                    'cheque_id' => null,
                    'settled' => false,
                    'sort_order' => (int) $model->payments()->max('sort_order') + 1,
                ]);
            }
        } else {
            $need = -$delta;
            $need = self::reducePaymentRows(
                $model->payments()
                    ->where('method', self::METHOD_CREDIT)
                    ->where('settled', false)
                    ->orderByDesc('sort_order')
                    ->orderByDesc('id')
                    ->get(),
                $need
            );
            if ($need > 0.001 && $strict) {
                throw new RuntimeException('مبلغ سند از پرداخت ثبت‌شده کمتر شد؛ سهم نقد یا چک را دوباره مشخص کنید.');
            }
        }

        $model->unsetRelation('payments');
        self::refreshDocumentSummary($model);
    }

    public static function repairUncoveredInvoiceSplits(int $atelierId): void
    {
        if ($atelierId <= 0 || ! self::supportsSplits()) {
            return;
        }

        Invoice::query()
            ->where('atelier_id', $atelierId)
            ->whereHas('payments')
            ->orderBy('id')
            ->chunkById(100, function ($invoices) {
                foreach ($invoices as $invoice) {
                    $invoice->load('payments');
                    $payable = PurchaseVatService::payableAmount($invoice);
                    $sum = round((float) $invoice->payments->sum('amount'), 2);
                    if (abs($payable - $sum) < 0.01) {
                        continue;
                    }
                    self::alignSplitsToDocumentAmount($invoice, false);
                }
            });
    }

    /**
     * از انتهای ردیف‌های پرداخت کم می‌کند تا سند با مبلغ جدید (بعد از تخفیف) یکی شود.
     *
     * @param  \Illuminate\Support\Collection<int, DocumentPayment>  $rows
     */
    protected static function reducePaymentRows($rows, float $need): float
    {
        foreach ($rows as $row) {
            if ($need <= 0.001) {
                break;
            }
            $rowAmount = round((float) $row->amount, 2);
            if ($rowAmount <= 0.001) {
                continue;
            }
            if ($rowAmount - $need <= 0.001) {
                $need = round($need - $rowAmount, 2);
                $row->delete();
            } else {
                $row->update(['amount' => round($rowAmount - $need, 2)]);
                $need = 0;
            }
        }

        return round(max(0, $need), 2);
    }

    /**
     * تسویه نسیه با ظهرنویسی چک دریافتی — بدون برداشت از حساب نقد.
     * اگر مبلغ چک بیشتر از مانده نسیه باشد، فقط بدهی سند تسویه می‌شود و مابقی به پیش‌پرداخت ذینفع می‌رود.
     *
     * @return array{payment: DocumentPayment, settled_amount: float, advance_amount: float}
     */
    public static function settleCreditWithReceivedCheque(Model $model, Cheque $cheque): array
    {
        if (! $model instanceof Expense && ! $model instanceof Invoice) {
            throw new RuntimeException('این سند قابل تسویه با ظهرنویسی چک نیست.');
        }
        if ((int) $model->atelier_id !== (int) $cheque->atelier_id) {
            throw new RuntimeException('چک و سند متعلق به یک فروشگاه نیستند.');
        }
        if ($cheque->type !== Cheque::TYPE_RECEIVED) {
            throw new RuntimeException('فقط چک دریافتی قابل ظهرنویسی است.');
        }
        if ($cheque->status !== Cheque::STATUS_PENDING) {
            throw new RuntimeException('فقط چک در انتظار وصول قابل ظهرنویسی است.');
        }

        $chequeAmount = round((float) $cheque->amount, 2);
        if ($chequeAmount < 0.01) {
            throw new RuntimeException('مبلغ چک نامعتبر است.');
        }

        if (! self::supportsSplits()) {
            throw new RuntimeException('ظهرنویسی چک در این نسخه فعال نیست.');
        }

        self::alignSplitsToDocumentAmount($model);

        // سند نسیهٔ قدیمی بدون ردیف document_payments
        if (! $model->payments()->exists()
            && ($model->payment_method ?? '') === self::METHOD_CREDIT
            && ($model->payment_status ?? '') === self::STATUS_UNPAID
        ) {
            DocumentPayment::create([
                'atelier_id' => (int) $model->atelier_id,
                'invoice_id' => $model instanceof Invoice ? $model->id : null,
                'expense_id' => $model instanceof Expense ? $model->id : null,
                'method' => self::METHOD_CREDIT,
                'amount' => self::documentPayableAmount($model),
                'shop_account_id' => null,
                'cheque_id' => null,
                'settled' => false,
                'sort_order' => 0,
            ]);
            $model->unsetRelation('payments');
        }

        $remaining = self::remainingCredit($model);
        if ($remaining <= 0.001) {
            throw new RuntimeException('بدهی نسیه برای این سند باقی نمانده است.');
        }

        $settledAmount = min($chequeAmount, $remaining);
        $advanceAmount = round($chequeAmount - $settledAmount, 2);

        $left = $settledAmount;
        $creditQuery = $model->payments()->where('method', self::METHOD_CREDIT)->where('settled', false);
        foreach ($creditQuery->orderBy('sort_order')->orderBy('id')->get() as $row) {
            if ($left <= 0.001) {
                break;
            }
            $rowAmount = round((float) $row->amount, 2);
            if ($rowAmount - $left <= 0.001) {
                $row->update(['settled' => true]);
                $left = round($left - $rowAmount, 2);
            } else {
                $row->update(['amount' => round($rowAmount - $left, 2)]);
                $left = 0;
            }
        }

        $payment = DocumentPayment::create([
            'atelier_id' => (int) $model->atelier_id,
            'invoice_id' => $model instanceof Invoice ? $model->id : null,
            'expense_id' => $model instanceof Expense ? $model->id : null,
            'method' => self::METHOD_CHEQUE,
            'amount' => $settledAmount,
            'shop_account_id' => null,
            'cheque_id' => $cheque->id,
            'settled' => true,
            'sort_order' => (int) $model->payments()->max('sort_order') + 1,
        ]);

        self::refreshDocumentSummary($model);

        return [
            'payment' => $payment,
            'settled_amount' => $settledAmount,
            'advance_amount' => $advanceAmount,
        ];
    }

    /**
     * برگشت تسویه ظهرنویسی: حذف ردیف پرداخت چک و بازگرداندن مبلغ به نسیه.
     */
    public static function untransferReceivedChequePayment(Model $model, DocumentPayment $payment): void
    {
        if (! self::supportsSplits()) {
            return;
        }
        if ((int) $payment->cheque_id <= 0 || $payment->method !== self::METHOD_CHEQUE || ! $payment->settled) {
            throw new RuntimeException('پرداخت ظهرنویسی معتبر نیست.');
        }

        $amount = round((float) $payment->amount, 2);
        $payment->delete();

        $open = $model->payments()
            ->where('method', self::METHOD_CREDIT)
            ->where('settled', false)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
        if ($open) {
            $open->update(['amount' => round((float) $open->amount + $amount, 2)]);
        } else {
            DocumentPayment::create([
                'atelier_id' => (int) $model->atelier_id,
                'invoice_id' => $model instanceof Invoice ? $model->id : null,
                'expense_id' => $model instanceof Expense ? $model->id : null,
                'method' => self::METHOD_CREDIT,
                'amount' => $amount,
                'shop_account_id' => null,
                'cheque_id' => null,
                'settled' => false,
                'sort_order' => (int) $model->payments()->max('sort_order') + 1,
            ]);
        }

        $model->unsetRelation('payments');
        self::refreshDocumentSummary($model);
    }

    public static function assertCanDebit(int $atelierId, int $shopAccountId, float $amount, ?Model $ignorePaidDocument = null): void
    {
        $account = ShopAccount::find($shopAccountId);
        if (! $account || (int) $account->atelier_id !== $atelierId) {
            throw new RuntimeException('حساب انتخاب‌شده متعلق به این فروشگاه نیست.');
        }
        if (! $account->is_active) {
            throw new RuntimeException('حساب انتخاب‌شده غیرفعال است.');
        }

        $available = ShopAccountBalanceService::availableBalance($account, $ignorePaidDocument);
        if (round($amount, 2) - $available > 0.001) {
            throw new RuntimeException(
                'موجودی حساب «'.$account->name.'» کافی نیست. موجودی: '.number_format($available).' — مبلغ: '.number_format($amount)
            );
        }
    }

    public static function attachIssuedCheque(Model $model, array $chequeFields, string $userName, ?float $amount = null): Cheque
    {
        $atelierId = (int) $model->atelier_id;
        $leafId = isset($chequeFields['cheque_book_leaf_id']) ? (int) $chequeFields['cheque_book_leaf_id'] : 0;
        $leaf = null;
        $chequeNumber = trim((string) ($chequeFields['cheque_number'] ?? ''));
        $bankName = $chequeFields['bank_name'] ?? null;

        if ($leafId > 0) {
            $consumed = ChequeBookService::consumeLeaf($atelierId, $leafId);
            $leaf = $consumed['leaf'];
            $chequeNumber = $consumed['cheque_number'];
            if ($bankName === null || $bankName === '') {
                $bankName = $consumed['bank_name'];
            }
        }

        if ($chequeNumber === '') {
            throw new RuntimeException('شماره چک یا برگه دسته چک الزامی است.');
        }

        $payload = [
            'atelier_id' => $atelierId,
            'type' => Cheque::TYPE_ISSUED,
            'cheque_number' => $chequeNumber,
            'bank_name' => $bankName,
            'payee' => $chequeFields['payee'] ?? null,
            'amount' => $amount !== null ? $amount : self::documentPayableAmount($model),
            'issue_date' => $chequeFields['issue_date'] ?? null,
            'due_date' => $chequeFields['due_date'],
            'title' => $chequeFields['title'] ?? $model->title,
            'expense_type' => $model instanceof Expense ? ($model->type ?: 'جاری') : 'جاری',
            'status' => Cheque::STATUS_PENDING,
            'expense_id' => $model instanceof Expense ? $model->id : null,
            'invoice_id' => $model instanceof Invoice ? $model->id : null,
            'shop_account_id' => $model->shop_account_id,
            'user_name' => $userName,
            'note' => $chequeFields['note'] ?? null,
        ];
        if ($leaf && Schema::hasColumn('cheques', 'cheque_book_leaf_id')) {
            $payload['cheque_book_leaf_id'] = $leaf->id;
        }

        $cheque = Cheque::create($payload);

        if ($leaf) {
            ChequeBookService::markLeafUsed($leaf, $cheque);
        }

        if (Schema::hasColumn($model->getTable(), 'cheque_id') && ! $model->cheque_id) {
            $model->update(['cheque_id' => $cheque->id]);
        }

        return $cheque;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected static function applyIssuedChequeEdits(Cheque $cheque, array $fields): void
    {
        $payload = [];
        if (! empty($fields['cheque_number'])) {
            $payload['cheque_number'] = $fields['cheque_number'];
        }
        if (array_key_exists('bank_name', $fields)) {
            $payload['bank_name'] = $fields['bank_name'] ?: null;
        }
        if (array_key_exists('payee', $fields)) {
            $payload['payee'] = $fields['payee'] ?: null;
        }
        $due = self::parseJalaliDate($fields['due_date'] ?? null);
        if ($due) {
            $payload['due_date'] = $due;
        }
        if ($payload !== []) {
            $cheque->update($payload);
        }
    }

    public static function linkExistingCheque(Model $model, int $chequeId, ?float $amount = null): Cheque
    {
        $cheque = Cheque::find($chequeId);
        if (! $cheque || (int) $cheque->atelier_id !== (int) $model->atelier_id) {
            throw new RuntimeException('چک متعلق به این فروشگاه نیست.');
        }
        if ($cheque->type !== Cheque::TYPE_ISSUED) {
            throw new RuntimeException('فقط چک صادره را می‌توان به هزینه/فاکتور وصل کرد.');
        }
        if ($cheque->status !== Cheque::STATUS_PENDING) {
            throw new RuntimeException('فقط چک در انتظار وصول قابل اتصال است.');
        }
        $linkedToThis = ($model instanceof Expense && (int) $cheque->expense_id === (int) $model->id)
            || ($model instanceof Invoice && (int) $cheque->invoice_id === (int) $model->id);
        if (! $linkedToThis && ($cheque->expense_id || $cheque->invoice_id || $cheque->purchase_id)) {
            throw new RuntimeException('این چک قبلاً به سند دیگری وصل شده است.');
        }

        $payload = [
            'shop_account_id' => $model->shop_account_id ?: $cheque->shop_account_id,
            'amount' => $amount !== null ? $amount : self::documentPayableAmount($model),
        ];
        if ($model instanceof Expense) {
            $payload['expense_id'] = $model->id;
            $payload['expense_type'] = $model->type ?: 'جاری';
        } else {
            $payload['invoice_id'] = $model->id;
        }
        $cheque->update($payload);

        if (Schema::hasColumn($model->getTable(), 'cheque_id') && ! $model->cheque_id) {
            $model->update(['cheque_id' => $cheque->id]);
        }

        return $cheque->fresh();
    }

    public static function attachChequeFromRequest(Model $model, array $fields, string $userName): ?Cheque
    {
        if (self::supportsSplits()) {
            return self::persistSplits($model, $fields, $userName);
        }

        if (($model->payment_method ?? '') !== self::METHOD_CHEQUE) {
            return null;
        }
        if (! empty($fields['cheque_id'])) {
            return self::linkExistingCheque($model, (int) $fields['cheque_id']);
        }
        if (empty($fields['cheque']) || ! is_array($fields['cheque'])) {
            throw new RuntimeException('برای پرداخت چکی مشخصات چک یا شناسه چک لازم است.');
        }

        $cheque = $fields['cheque'];
        $cheque['due_date'] = self::parseJalaliDate($cheque['due_date'] ?? null);
        $cheque['issue_date'] = self::parseJalaliDate($cheque['issue_date'] ?? null);
        if (! $cheque['due_date']) {
            throw new RuntimeException('تاریخ سررسید چک الزامی است.');
        }

        return self::attachIssuedCheque($model, $cheque, $userName);
    }

    public static function persistSplits(Model $model, array $fields, string $userName): ?Cheque
    {
        $splits = self::splitsFromFields($fields, self::documentPayableAmount($model), $model);
        $firstCheque = null;

        foreach ($splits as $index => $split) {
            $chequeId = $split['cheque_id'] ?? null;
            if ($split['method'] === self::METHOD_CHEQUE) {
                if (! empty($split['cheque_id'])) {
                    $cheque = self::linkExistingCheque($model, (int) $split['cheque_id'], (float) $split['amount']);
                    if (! empty($split['cheque']) && is_array($split['cheque'])) {
                        self::applyIssuedChequeEdits($cheque, $split['cheque']);
                    }
                } else {
                    $chequePayload = $split['cheque'] ?? [];
                    $chequePayload['due_date'] = self::parseJalaliDate($chequePayload['due_date'] ?? null);
                    $chequePayload['issue_date'] = self::parseJalaliDate($chequePayload['issue_date'] ?? null);
                    if (empty($chequePayload['due_date'])) {
                        throw new RuntimeException('تاریخ سررسید چک الزامی است.');
                    }
                    $cheque = self::attachIssuedCheque($model, $chequePayload, $userName, (float) $split['amount']);
                    if (! empty($split['shop_account_id']) && ! $cheque->shop_account_id) {
                        $cheque->update(['shop_account_id' => $split['shop_account_id']]);
                    }
                }
                $chequeId = $cheque->id;
                if (! $firstCheque) {
                    $firstCheque = $cheque;
                }
            }

            DocumentPayment::create([
                'atelier_id' => (int) $model->atelier_id,
                'invoice_id' => $model instanceof Invoice ? $model->id : null,
                'expense_id' => $model instanceof Expense ? $model->id : null,
                'method' => $split['method'],
                'amount' => $split['amount'],
                'shop_account_id' => $split['shop_account_id'],
                'cheque_id' => $chequeId,
                'settled' => (bool) $split['settled'],
                'sort_order' => $index,
            ]);
        }

        self::refreshDocumentSummary($model);

        return $firstCheque;
    }

    public static function replaceSplits(Model $model, array $fields, string $userName): void
    {
        if (! self::supportsSplits()) {
            return;
        }

        $model->loadMissing('payments.cheque');
        $upcoming = self::splitsFromFields($fields, self::documentPayableAmount($model), $model);
        $keepChequeIds = [];
        foreach ($upcoming as $split) {
            if (! empty($split['cheque_id'])) {
                $keepChequeIds[] = (int) $split['cheque_id'];
            }
        }

        foreach ($model->payments as $row) {
            if ($row->cheque && $row->cheque->status === Cheque::STATUS_CLEARED) {
                throw new RuntimeException('این سند چک وصول‌شده دارد و روش پرداخت قابل تغییر نیست.');
            }
        }
        foreach ($model->payments as $row) {
            if (
                $row->cheque
                && $row->cheque->status === Cheque::STATUS_PENDING
                && ! in_array((int) $row->cheque_id, $keepChequeIds, true)
            ) {
                $row->cheque->update([
                    'status' => Cheque::STATUS_CANCELLED,
                    'invoice_id' => $model instanceof Invoice ? null : $row->cheque->invoice_id,
                    'expense_id' => $model instanceof Expense ? null : $row->cheque->expense_id,
                ]);
            }
        }
        $model->payments()->delete();
        if (Schema::hasColumn($model->getTable(), 'cheque_id')) {
            $model->update(['cheque_id' => null]);
        }
        $model->unsetRelation('payments');
        self::persistSplits($model, $fields, $userName);
    }

    public static function ensureLegacySplit(Model $model): void
    {
        if (! self::supportsSplits() || $model->payments()->exists()) {
            return;
        }
        $method = self::normalizeMethod($model->payment_method) ?: self::METHOD_ACCOUNT;
        if ($method === self::METHOD_MIXED) {
            $method = $model->shop_account_id ? self::METHOD_ACCOUNT : self::METHOD_CREDIT;
        }
        $settled = self::isPaid($model) || $method === self::METHOD_ACCOUNT;
        DocumentPayment::create([
            'atelier_id' => (int) $model->atelier_id,
            'invoice_id' => $model instanceof Invoice ? $model->id : null,
            'expense_id' => $model instanceof Expense ? $model->id : null,
            'method' => $method,
            'amount' => self::documentPayableAmount($model),
            'shop_account_id' => $model->shop_account_id,
            'cheque_id' => $model->cheque_id ?? null,
            'settled' => $settled,
            'sort_order' => 0,
        ]);
    }

    /**
     * مبلغ قابل پرداخت سند = پایه + ارزش افزوده (نه فقط amount پایه).
     */
    public static function documentPayableAmount(Model $model): float
    {
        if ($model instanceof Invoice || $model instanceof Expense) {
            return PurchaseVatService::payableAmount($model);
        }

        return round((float) ($model->amount ?? 0), 2);
    }

    /**
     * خروج نقد / تسویهٔ فاکتور یا هزینه در بازهٔ تاریخ.
     * نقد از حساب، چک صادرهٔ پاس‌شده، ظهرنویسی چک دریافتی، و مصرف پیش‌پرداخت ذینفع.
     * نسیهٔ باز حساب نمی‌شود.
     *
     * @param  'invoices'|'expenses'  $kind
     */
    public static function cashOutflowInRange(int $atelierId, string $from, string $to, string $kind): float
    {
        $total = 0.0;

        if (self::supportsSplits()) {
            $base = DocumentPayment::query()
                ->where('atelier_id', $atelierId)
                ->where('settled', true);

            if ($kind === 'invoices') {
                $base->whereNotNull('invoice_id');
            } else {
                $base->whereNotNull('expense_id')
                    ->whereHas('expense', function ($expense) {
                        $expense->where('type', 'جاری');
                        if (CustomerCreditExpenseService::supports()) {
                            $expense->whereNull('credit_source');
                        }
                    });
            }

            // نقد از حساب / تسویه نسیه از حساب / چک صادره پاس‌شده
            $cashQuery = (clone $base)->whereNotNull('shop_account_id');
            $cashQuery->where(function ($outer) use ($from, $to) {
                $outer->where(function ($q) use ($from, $to) {
                    $q->where('method', self::METHOD_ACCOUNT)
                        ->whereDate('created_at', '>=', $from)
                        ->whereDate('created_at', '<=', $to);
                })->orWhere(function ($q) use ($from, $to) {
                    $q->where('method', self::METHOD_CREDIT)
                        ->whereDate('updated_at', '>=', $from)
                        ->whereDate('updated_at', '<=', $to);
                })->orWhere(function ($q) use ($from, $to) {
                    $q->where('method', self::METHOD_CHEQUE)
                        ->whereHas('cheque', function ($cheque) use ($from, $to) {
                            $cheque->where('status', Cheque::STATUS_CLEARED)
                                ->whereDate('cleared_at', '>=', $from)
                                ->whereDate('cleared_at', '<=', $to);
                        });
                });
            });
            $total += (float) $cashQuery->sum('amount');

            // ظهرنویسی چک دریافتی + مصرف پیش‌پرداخت (بدون برداشت از حساب نقد)
            $nonCashQuery = (clone $base)->where(function ($outer) use ($from, $to) {
                $outer->where(function ($q) use ($from, $to) {
                    $q->where('method', self::METHOD_CHEQUE)
                        ->whereHas('cheque', function ($cheque) use ($from, $to) {
                            $cheque->where('status', Cheque::STATUS_TRANSFERRED)
                                ->whereNotNull('transferred_at')
                                ->whereDate('transferred_at', '>=', $from)
                                ->whereDate('transferred_at', '<=', $to);
                        });
                })->orWhere(function ($q) use ($from, $to) {
                    $q->where('method', self::METHOD_ADVANCE)
                        ->whereDate('created_at', '>=', $from)
                        ->whereDate('created_at', '<=', $to);
                });
            });
            $total += (float) $nonCashQuery->sum('amount');
        }

        $total += self::legacyCashOutflowInRange($atelierId, $from, $to, $kind);

        return round($total, 2);
    }

    /**
     * فاکتور/هزینهٔ قدیمی بدون ردیف document_payments.
     *
     * @param  'invoices'|'expenses'  $kind
     */
    protected static function legacyCashOutflowInRange(int $atelierId, string $from, string $to, string $kind): float
    {
        $query = $kind === 'invoices'
            ? Invoice::query()->where('atelier_id', $atelierId)
            : Expense::query()->where('atelier_id', $atelierId)->where('type', 'جاری');

        if ($kind === 'expenses') {
            CustomerCreditExpenseService::excludeAllCustomerCredit($query);
        }

        if (self::supportsSplits()) {
            $query->whereDoesntHave('payments');
        }

        $hasStatus = Schema::hasColumn($query->getModel()->getTable(), 'payment_status');
        $hasPaidAt = Schema::hasColumn($query->getModel()->getTable(), 'paid_at');

        $account = (clone $query)
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhere('payment_method', '')
                    ->orWhere('payment_method', self::METHOD_ACCOUNT)
                    ->orWhere('payment_method', self::METHOD_MIXED);
            })
            ->whereNotNull('shop_account_id')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to);

        if ($hasStatus) {
            $account->where(function ($q) {
                $q->where('payment_status', self::STATUS_PAID)
                    ->orWhereNull('payment_status');
            });
        }

        $cheque = (clone $query)
            ->where('payment_method', self::METHOD_CHEQUE)
            ->whereHas('cheque', function ($c) use ($from, $to) {
                $c->where('status', Cheque::STATUS_CLEARED)
                    ->whereDate('cleared_at', '>=', $from)
                    ->whereDate('cleared_at', '<=', $to);
            });

        $credit = (clone $query)
            ->where('payment_method', self::METHOD_CREDIT)
            ->whereNotNull('shop_account_id');

        if ($hasStatus) {
            $credit->where('payment_status', self::STATUS_PAID);
        }

        if ($hasPaidAt) {
            $credit->whereDate('paid_at', '>=', $from)->whereDate('paid_at', '<=', $to);
        } else {
            $credit->whereDate('updated_at', '>=', $from)->whereDate('updated_at', '<=', $to);
        }

        return (float) $account->sum('amount')
            + (float) $cheque->sum('amount')
            + (float) $credit->sum('amount');
    }

    /**
     * بدهی واقعی باز فاکتور خرید در بازه (نسیه settled=false + فاکتور unpaid بدون ردیف پرداخت).
     * با «جمع مبلغ فاکتور − خروج نقد» فرق دارد؛ تبدیل به سرمایه و تسویهٔ غیرنقد اینجا صفر می‌شوند.
     */
    public static function openInvoiceCreditInRange(int $atelierId, string $from, string $to): float
    {
        if (! self::supports(new Invoice())) {
            $q = Invoice::query()
                ->where('atelier_id', $atelierId)
                ->whereDate('date', '>=', $from)
                ->whereDate('date', '<=', $to);
            if (Schema::hasColumn('invoices', 'payment_status')) {
                $q->whereIn('payment_status', [self::STATUS_UNPAID, self::STATUS_PARTIAL]);
            }

            return round((float) $q->sum('amount'), 2);
        }

        $invoiceIds = Invoice::query()
            ->where('atelier_id', $atelierId)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->select('id');

        $creditOpen = 0.0;
        if (Schema::hasTable('document_payments')) {
            $creditOpen = (float) DocumentPayment::query()
                ->where('atelier_id', $atelierId)
                ->where('method', self::METHOD_CREDIT)
                ->where('settled', false)
                ->whereIn('invoice_id', $invoiceIds)
                ->sum('amount');
        }

        $legacyOpen = 0.0;
        if (Schema::hasColumn('invoices', 'payment_status')) {
            $legacy = Invoice::query()
                ->where('atelier_id', $atelierId)
                ->whereDate('date', '>=', $from)
                ->whereDate('date', '<=', $to)
                ->where('payment_status', self::STATUS_UNPAID);
            if (Schema::hasTable('document_payments')) {
                $legacy->whereDoesntHave('payments');
            }
            $legacyOpen = (float) $legacy->sum('amount');
        }

        return round($creditOpen + $legacyOpen, 2);
    }

    /**
     * پوشش فاکتورهای تاریخ‌دار همین بازه: تخفیف، مالیات، قابل پرداخت، چک باز، نسیه، و مبلغ بدون ردیف پرداخت.
     *
     * @return array{
     *   invoice_vat: float,
     *   invoice_discount: float,
     *   invoice_payable: float,
     *   invoice_settled: float,
     *   invoice_pending_cheque: float,
     *   invoice_open_credit: float,
     *   invoice_uncovered: float,
     *   invoice_overpaid: float
     * }
     */
    public static function invoiceCoverageInRange(int $atelierId, string $from, string $to): array
    {
        $empty = [
            'invoice_vat' => 0.0,
            'invoice_discount' => 0.0,
            'invoice_payable' => 0.0,
            'invoice_settled' => 0.0,
            'invoice_pending_cheque' => 0.0,
            'invoice_open_credit' => 0.0,
            'invoice_uncovered' => 0.0,
            'invoice_overpaid' => 0.0,
        ];

        $query = Invoice::query()
            ->where('atelier_id', $atelierId)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to);
        if (self::supportsSplits()) {
            $query->with(['payments.cheque']);
        }

        $totals = $empty;
        $hasDiscount = Schema::hasColumn('invoices', 'discount_amount');
        $hasStatus = Schema::hasColumn('invoices', 'payment_status');

        foreach ($query->get() as $invoice) {
            $payable = PurchaseVatService::payableAmount($invoice);
            $totals['invoice_vat'] += PurchaseVatService::vatAmount($invoice);
            $totals['invoice_discount'] += $hasDiscount ? (float) ($invoice->discount_amount ?? 0) : 0.0;
            $totals['invoice_payable'] += $payable;

            $payments = self::supportsSplits() ? $invoice->payments : collect();
            if ($payments->isEmpty()) {
                $status = $hasStatus ? (string) ($invoice->payment_status ?? self::STATUS_PAID) : self::STATUS_PAID;
                if ($status === self::STATUS_UNPAID || $status === self::STATUS_PARTIAL) {
                    $totals['invoice_open_credit'] += $payable;
                } else {
                    $totals['invoice_settled'] += $payable;
                }
                continue;
            }

            $splitSum = 0.0;
            foreach ($payments as $row) {
                $amount = round((float) $row->amount, 2);
                $splitSum += $amount;
                $chequeStatus = $row->cheque->status ?? null;
                if ($row->method === self::METHOD_CHEQUE) {
                    $cleared = in_array($chequeStatus, [Cheque::STATUS_CLEARED, Cheque::STATUS_TRANSFERRED], true);
                    if ($cleared || $row->settled) {
                        $totals['invoice_settled'] += $amount;
                    } else {
                        $totals['invoice_pending_cheque'] += $amount;
                    }
                    continue;
                }
                if ($row->method === self::METHOD_CREDIT && ! $row->settled) {
                    $totals['invoice_open_credit'] += $amount;
                    continue;
                }
                if ($row->settled) {
                    $totals['invoice_settled'] += $amount;
                    continue;
                }
                $totals['invoice_open_credit'] += $amount;
            }

            $gap = round($payable - $splitSum, 2);
            if ($gap > 0.01) {
                $totals['invoice_uncovered'] += $gap;
            } elseif ($gap < -0.01) {
                $totals['invoice_overpaid'] += -$gap;
            }
        }

        foreach ($totals as $key => $value) {
            $totals[$key] = round((float) $value, 2);
        }

        return $totals;
    }

    public static function parseJalaliDate($parts): ?string
    {
        if (! is_array($parts) || empty($parts['year']) || empty($parts['month']) || empty($parts['day'])) {
            return null;
        }

        return (new Jalalian((int) $parts['year'], (int) $parts['month'], (int) $parts['day']))
            ->toCarbon()
            ->format('Y-m-d');
    }
}
