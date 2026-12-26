<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingVoucher;
use App\Models\DocumentPayment;
use App\Models\EmployeePayrollPayment;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AccountingDocumentPoster
{
    public static function syncInvoice(Invoice $invoice): ?AccountingVoucher
    {
        $invoice->loadMissing(['payments', 'rawMaterialLots']);
        // اگر ردیف به فاکتور نسیه اضافه شده و amount عوض شده، سهم نسیه را هم‌تراز کن
        DocumentPaymentService::alignSplitsToDocumentAmount($invoice);
        $invoice->loadMissing(['payments', 'rawMaterialLots']);

        $main = self::syncDocument(
            (int) $invoice->atelier_id,
            AccountingVoucher::SOURCE_INVOICE,
            (int) $invoice->id,
            function () use ($invoice) {
                return self::postInvoice($invoice->fresh(['payments', 'rawMaterialLots']));
            },
            $invoice
        );
        self::syncVatVoucher($invoice);

        return $main;
    }

    public static function reverseInvoice(Invoice $invoice): void
    {
        self::reverseDocumentPayments($invoice);
        AccountingVoucherService::reversePostedIfAny(
            (int) $invoice->atelier_id,
            AccountingVoucher::SOURCE_INVOICE_VAT,
            (int) $invoice->id
        );
        AccountingVoucherService::reversePostedIfAny(
            (int) $invoice->atelier_id,
            AccountingVoucher::SOURCE_INVOICE,
            (int) $invoice->id
        );
    }

    public static function syncExpense(Expense $expense, ?string $payrollType = null): ?AccountingVoucher
    {
        $expense->loadMissing(['payments']);
        DocumentPaymentService::alignSplitsToDocumentAmount($expense);
        $expense->loadMissing(['payments']);

        $main = self::syncDocument(
            (int) $expense->atelier_id,
            AccountingVoucher::SOURCE_EXPENSE,
            (int) $expense->id,
            function () use ($expense, $payrollType) {
                return self::postExpense($expense, $payrollType);
            },
            $expense
        );
        self::syncVatVoucher($expense);

        return $main;
    }

    public static function reverseExpense(Expense $expense): void
    {
        self::reverseDocumentPayments($expense);
        AccountingVoucherService::reversePostedIfAny(
            (int) $expense->atelier_id,
            AccountingVoucher::SOURCE_EXPENSE_VAT,
            (int) $expense->id
        );
        AccountingVoucherService::reversePostedIfAny(
            (int) $expense->atelier_id,
            AccountingVoucher::SOURCE_EXPENSE,
            (int) $expense->id
        );
    }

    public static function postPaymentSettle(DocumentPayment $payment, Model $document): ?AccountingVoucher
    {
        $atelierId = (int) $payment->atelier_id;
        $amount = round((float) $payment->amount, 2);
        $shopAccountId = (int) ($payment->shop_account_id ?? 0);
        if ($atelierId <= 0 || $amount < 0.01 || $shopAccountId <= 0 || ! AccountingLedger::ready()) {
            return null;
        }

        try {
            return AccountingVoucherService::post(
                $atelierId,
                self::documentDate($document),
                'تسویه نسیه سند #'.(int) $document->id,
                AccountingVoucher::SOURCE_DOCUMENT_PAYMENT,
                (int) $payment->id,
                [
                    [
                        'account_id' => AccountingLedger::mapped($atelierId, 'document_payment.ap'),
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'بستن حساب پرداختنی',
                    ],
                    [
                        'account_id' => AccountingLedger::shopCashAccountId($atelierId, $shopAccountId),
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'پرداخت از حساب',
                    ],
                ]
            );
        } catch (RuntimeException $e) {
            Log::error('سند تسویه ثبت نشد', [
                'payment_id' => $payment->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public static function postInvoice(Invoice $invoice): ?AccountingVoucher
    {
        $atelierId = (int) $invoice->atelier_id;
        $payable = PurchaseVatService::payableAmount($invoice);
        if ($atelierId <= 0 || (int) $invoice->id <= 0 || $payable < 0.01 || ! AccountingLedger::ready()) {
            return null;
        }

        $invoice->loadMissing(['payments', 'rawMaterialLots']);

        try {
            $lines = [];
            // هر نوع قلم به حساب وصل‌شده در درخت بدهکار می‌شود (مبلغ قابل‌پرداخت همان نوع).
            // سند VAT جداگانه مالیات را از همان حساب‌ها به ۱۱۵۰۱ منتقل می‌کند.
            foreach (self::scaledKindAmounts($invoice, $payable, false) as $kind => $amount) {
                AccountingLedger::push(
                    $lines,
                    self::invoiceItemAccountId($atelierId, $kind),
                    $amount,
                    0,
                    InvoiceItem::postingLabel($kind)
                );
            }
            self::appendPaymentCredits($lines, $atelierId, $invoice, $payable);

            if (count($lines) < 2) {
                return null;
            }

            return AccountingVoucherService::post(
                $atelierId,
                self::documentDate($invoice),
                'فاکتور خرید #'.$invoice->id.' — '.$invoice->title,
                AccountingVoucher::SOURCE_INVOICE,
                (int) $invoice->id,
                $lines
            );
        } catch (RuntimeException $e) {
            Log::error('سند فاکتور ثبت نشد', [
                'invoice_id' => $invoice->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public static function postExpense(Expense $expense, ?string $payrollType = null): ?AccountingVoucher
    {
        $atelierId = (int) $expense->atelier_id;
        $base = round((float) $expense->amount, 2);
        $payable = PurchaseVatService::payableAmount($expense);
        if ($atelierId <= 0 || (int) $expense->id <= 0 || $payable < 0.01 || ! AccountingLedger::ready()) {
            return null;
        }

        $source = (string) ($expense->credit_source ?? '');
        if ($source === CustomerCreditExpenseService::SOURCE_LOYALTY
            || $source === CustomerCreditExpenseService::SOURCE_RETURN) {
            return null;
        }

        $expense->loadMissing(['payments']);

        try {
            $lines = [];
            if ($source === CustomerCreditExpenseService::SOURCE_MANUAL) {
                AccountingLedger::push(
                    $lines,
                    AccountingLedger::mapped($atelierId, 'expense.manual_credit_grant.loyalty'),
                    $base,
                    0,
                    'اعطای اعتبار دستی'
                );
                AccountingLedger::push(
                    $lines,
                    AccountingLedger::mapped($atelierId, 'expense.manual_credit_grant.ar'),
                    0,
                    $base,
                    'بدهی به مشتری'
                );
            } else {
                foreach (self::expenseDebitLines($expense, $payable, $payrollType) as $debit) {
                    AccountingLedger::push(
                        $lines,
                        $debit['account_id'],
                        $debit['amount'],
                        0,
                        $debit['description']
                    );
                }
                self::appendPaymentCredits($lines, $atelierId, $expense, $payable);
            }

            if (count($lines) < 2) {
                return null;
            }

            return AccountingVoucherService::post(
                $atelierId,
                self::documentDate($expense),
                ($expense->title ?: 'هزینه').' #'.$expense->id,
                AccountingVoucher::SOURCE_EXPENSE,
                (int) $expense->id,
                $lines
            );
        } catch (RuntimeException $e) {
            Log::error('سند هزینه ثبت نشد', [
                'expense_id' => $expense->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * سند جدا برای ارزش افزوده خرید: بدهکار ۱۱۵۰۱ / بستانکار موجودی یا هزینه.
     *
     * @param  Invoice|Expense  $document
     */
    protected static function syncVatVoucher(Model $document): void
    {
        if (! ($document instanceof Invoice || $document instanceof Expense)) {
            return;
        }

        $atelierId = (int) $document->atelier_id;
        $sourceType = $document instanceof Invoice
            ? AccountingVoucher::SOURCE_INVOICE_VAT
            : AccountingVoucher::SOURCE_EXPENSE_VAT;
        $sourceId = (int) $document->id;

        if ($atelierId <= 0 || $sourceId <= 0 || ! AccountingLedger::ready()) {
            return;
        }

        AccountingVoucherService::reversePostedIfAny($atelierId, $sourceType, $sourceId);

        $vat = PurchaseVatService::vatAmount($document);
        if ($vat < 0.01) {
            return;
        }

        try {
            $vatEventKey = $document instanceof Invoice ? 'invoice_vat.vat_input' : 'expense_vat.vat_input';
            $lines = [[
                'account_id' => AccountingLedger::mapped($atelierId, $vatEventKey),
                'debit' => $vat,
                'credit' => 0,
                'description' => 'ارزش افزوده خرید',
            ]];
            if ($document instanceof Invoice) {
                foreach (self::scaledKindAmounts($document, $vat, true) as $kind => $amount) {
                    $lines[] = [
                        'account_id' => self::invoiceItemAccountId($atelierId, $kind),
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'جداسازی ارزش افزوده از '.InvoiceItem::postingLabel($kind),
                    ];
                }
            } else {
                foreach (self::expenseVatCreditLines($document, $vat) as $credit) {
                    $lines[] = [
                        'account_id' => $credit['account_id'],
                        'debit' => 0,
                        'credit' => $credit['amount'],
                        'description' => $credit['description'],
                    ];
                }
            }

            AccountingVoucherService::post(
                $atelierId,
                self::documentDate($document),
                'ارزش افزوده '.($document instanceof Invoice ? 'فاکتور' : 'هزینه').' #'.$document->id,
                $sourceType,
                $sourceId,
                $lines
            );
        } catch (RuntimeException $e) {
            Log::error('سند ارزش افزوده ثبت نشد', [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * @param  callable(): ?AccountingVoucher  $poster
     */
    protected static function syncDocument(
        int $atelierId,
        string $sourceType,
        int $sourceId,
        callable $poster,
        ?Model $document = null
    ): ?AccountingVoucher {
        if ($atelierId <= 0 || $sourceId <= 0 || ! AccountingLedger::ready()) {
            return null;
        }

        if ($document) {
            self::reverseDocumentPayments($document);
        }
        AccountingVoucherService::reversePostedIfAny($atelierId, $sourceType, $sourceId);

        return $poster();
    }

    protected static function reverseDocumentPayments(Model $model): void
    {
        $atelierId = (int) $model->atelier_id;
        if ($atelierId <= 0 || ! AccountingLedger::ready() || ! Schema::hasTable('document_payments')) {
            return;
        }

        $model->loadMissing('payments');
        foreach ($model->payments as $payment) {
            AccountingVoucherService::reversePostedIfAny(
                $atelierId,
                AccountingVoucher::SOURCE_DOCUMENT_PAYMENT,
                (int) $payment->id
            );
        }
    }

    /**
     * سهم هر نوع قلم از مبلغ هدف. فاکتور بدون قلم یکجا سرمایه است.
     *
     * @return array<string, float>
     */
    protected static function scaledKindAmounts(Invoice $invoice, float $target, bool $vatOnly): array
    {
        $target = round(max(0, $target), 2);
        if ($target < 0.01) {
            return [];
        }

        $invoice->loadMissing('items');
        $invoiceTarget = Schema::hasColumn('invoices', 'stock_target')
            ? (string) ($invoice->stock_target ?? '')
            : '';
        $amounts = [];
        if ($invoice->items->isEmpty()) {
            $amounts[InvoiceItem::STOCK_CAPITAL] = $target;

            return $amounts;
        }

        foreach ($invoice->items as $item) {
            $kind = $item->postingKind($invoiceTarget !== '' ? $invoiceTarget : null);
            $part = $vatOnly
                ? round((float) ($item->vat_amount ?? 0), 2)
                : round(max(0, (float) $item->total + (float) ($item->vat_amount ?? 0) - (float) ($item->discount_amount ?? 0)), 2);
            if ($part < 0.01) {
                continue;
            }
            $amounts[$kind] = round(($amounts[$kind] ?? 0) + $part, 2);
        }

        if ($amounts === []) {
            $amounts[InvoiceItem::STOCK_CAPITAL] = $target;

            return $amounts;
        }

        $sum = round(array_sum($amounts), 2);
        if ($sum < 0.01) {
            return [InvoiceItem::STOCK_CAPITAL => $target];
        }
        if (abs($sum - $target) <= 0.001) {
            return $amounts;
        }

        $scaled = [];
        $allocated = 0.0;
        $keys = array_keys($amounts);
        $last = $keys[count($keys) - 1];
        foreach ($amounts as $kind => $part) {
            if ($kind === $last) {
                $scaled[$kind] = round($target - $allocated, 2);
                break;
            }
            $share = round($target * ($part / $sum), 2);
            $scaled[$kind] = $share;
            $allocated = round($allocated + $share, 2);
        }

        return array_filter($scaled, static fn (float $amount) => $amount >= 0.01);
    }

    protected static function invoiceItemAccountId(int $atelierId, string $kind): int
    {
        if (! in_array($kind, InvoiceItem::postingTargets(), true)) {
            $kind = InvoiceItem::STOCK_CAPITAL;
        }
        $event = InvoiceItem::postingEventKey($kind);
        if (AccountingPostingMapService::overrideAccountId($atelierId, $event)) {
            return AccountingLedger::mapped($atelierId, $event);
        }
        $legacy = match ($kind) {
            InvoiceItem::STOCK_RAW => 'invoice.inv_raw',
            InvoiceItem::STOCK_PRODUCT => 'invoice.inv_catalog',
            default => null,
        };
        if ($legacy && AccountingPostingMapService::overrideAccountId($atelierId, $legacy)) {
            return AccountingLedger::mapped($atelierId, $legacy);
        }

        return AccountingLedger::mapped($atelierId, $event);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    protected static function appendPaymentCredits(array &$lines, int $atelierId, Model $model, float $amount): void
    {
        $credited = 0.0;
        if (Schema::hasTable('document_payments') && $model->relationLoaded('payments') && $model->payments->isNotEmpty()) {
            $model->loadMissing('payments.cheque');
            foreach ($model->payments as $payment) {
                $part = round((float) $payment->amount, 2);
                if ($part < 0.01) {
                    continue;
                }
                $method = DocumentPaymentService::normalizeMethod((string) $payment->method) ?: (string) $payment->method;

                // نسیهٔ تسویه‌شده با ظهرنویسی/اعتبار جداگانه سند خورده؛ دوباره در فاکتور ننویس
                if ($method === DocumentPaymentService::METHOD_ADVANCE) {
                    continue;
                }
                // چک دریافتی ظهرنویسی‌شده در SOURCE_CHEQUE_TRANSFER ثبت شده
                if ($method === DocumentPaymentService::METHOD_CHEQUE) {
                    $cheque = $payment->cheque;
                    if ($cheque && $cheque->type === \App\Models\Cheque::TYPE_RECEIVED) {
                        continue;
                    }
                }
                // نسیهٔ تسویه‌شده بدون حساب = جایگزین شده با چک/اعتبار
                $isExpense = $model instanceof Expense;
                if ($method === DocumentPaymentService::METHOD_CREDIT && $payment->settled) {
                    if ($payment->shop_account_id) {
                        self::pushCreditForSplit(
                            $lines,
                            $atelierId,
                            DocumentPaymentService::METHOD_ACCOUNT,
                            $part,
                            $payment->shop_account_id,
                            $isExpense
                        );
                        $credited += $part;
                    }
                    continue;
                }

                self::pushCreditForSplit($lines, $atelierId, $method, $part, $payment->shop_account_id, $isExpense);
                $credited += $part;
            }
            $gap = round($amount - $credited, 2);
            if ($gap >= 0.01) {
                AccountingLedger::push(
                    $lines,
                    AccountingLedger::mapped($atelierId, $model instanceof Expense ? 'expense.ap' : 'invoice.ap'),
                    0,
                    $gap,
                    'مانده پرداختنی'
                );
            } elseif ($gap <= -0.01) {
                // تخفیف خالص قابل‌پرداخت را از جمع پرداخت‌ها کمتر کرده؛ مازاد بستانکار سند را نامتوازن می‌کند.
                self::trimCredits($lines, -$gap);
            }

            return;
        }

        $method = DocumentPaymentService::normalizeMethod($model->payment_method ?? null)
            ?: (($model->shop_account_id && DocumentPaymentService::isPaid($model))
                ? DocumentPaymentService::METHOD_ACCOUNT
                : DocumentPaymentService::METHOD_CREDIT);
        self::pushCreditForSplit(
            $lines,
            $atelierId,
            $method,
            $amount,
            $model->shop_account_id ?? null,
            $model instanceof Expense
        );
    }

    /**
     * مازاد بستانکار (مثلاً وقتی تخفیف، قابل‌پرداخت را از پرداخت‌های قبلی کمتر کرده) را برمی‌دارد.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    protected static function trimCredits(array &$lines, float $need): void
    {
        $need = round($need, 2);
        for ($i = count($lines) - 1; $i >= 0 && $need >= 0.01; $i--) {
            $credit = round((float) ($lines[$i]['credit'] ?? 0), 2);
            if ($credit < 0.01) {
                continue;
            }
            $cut = round(min($credit, $need), 2);
            $lines[$i]['credit'] = round($credit - $cut, 2);
            $need = round($need - $cut, 2);
            if ((float) $lines[$i]['credit'] < 0.01 && (float) ($lines[$i]['debit'] ?? 0) < 0.01) {
                array_splice($lines, $i, 1);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    protected static function pushCreditForSplit(
        array &$lines,
        int $atelierId,
        string $method,
        float $amount,
        $shopAccountId,
        bool $forExpense = false
    ): void {
        $method = DocumentPaymentService::normalizeMethod($method) ?: $method;
        if ($method === DocumentPaymentService::METHOD_ACCOUNT && $shopAccountId) {
            AccountingLedger::push(
                $lines,
                AccountingLedger::shopCashAccountId($atelierId, (int) $shopAccountId),
                0,
                $amount,
                'پرداخت نقد'
            );

            return;
        }
        if ($method === DocumentPaymentService::METHOD_CHEQUE) {
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, $forExpense ? 'expense.cheque_payable' : 'invoice.cheque_payable'),
                0,
                $amount,
                'چک پرداختنی'
            );

            return;
        }

        AccountingLedger::push(
            $lines,
            AccountingLedger::mapped($atelierId, $forExpense ? 'expense.ap' : 'invoice.ap'),
            0,
            $amount,
            'حساب پرداختنی'
        );
    }

    /**
     * @return list<array{account_id: int, amount: float, description: string}>
     */
    protected static function expenseDebitLines(Expense $expense, float $payable, ?string $payrollType = null): array
    {
        $expense->loadMissing(['items']);
        if (! Schema::hasTable('expense_items') || $expense->items->isEmpty()) {
            return [[
                'account_id' => self::expenseDebitAccountId($expense, $payrollType),
                'amount' => $payable,
                'description' => $expense->title ?: 'هزینه',
            ]];
        }

        $lines = [];
        $allocated = 0.0;
        $items = $expense->items->values();
        $last = $items->count() - 1;
        foreach ($items as $index => $item) {
            /** @var ExpenseItem $item */
            $part = $index === $last
                ? round($payable - $allocated, 2)
                : $item->linePayable();
            if ($part < 0.01) {
                continue;
            }
            $allocated = round($allocated + $part, 2);
            $accountId = (int) ($item->accounting_account_id ?? 0);
            $lines[] = [
                'account_id' => $accountId > 0
                    ? self::validatedExpenseAccountId($expense, $accountId, $payrollType)
                    : self::expenseDebitAccountId($expense, $payrollType),
                'amount' => $part,
                'description' => $item->title ?: ($expense->title ?: 'هزینه'),
            ];
        }

        if ($lines === []) {
            return [[
                'account_id' => self::expenseDebitAccountId($expense, $payrollType),
                'amount' => $payable,
                'description' => $expense->title ?: 'هزینه',
            ]];
        }

        return $lines;
    }

    /**
     * @return list<array{account_id: int, amount: float, description: string}>
     */
    protected static function expenseVatCreditLines(Expense $expense, float $vat): array
    {
        $expense->loadMissing(['items']);
        if (! Schema::hasTable('expense_items') || $expense->items->isEmpty()) {
            return [[
                'account_id' => self::expenseDebitAccountId($expense, null),
                'amount' => $vat,
                'description' => 'جداسازی ارزش افزوده از هزینه',
            ]];
        }

        $lines = [];
        $allocated = 0.0;
        $items = $expense->items->values();
        $last = $items->count() - 1;
        foreach ($items as $index => $item) {
            /** @var ExpenseItem $item */
            $part = $index === $last
                ? round($vat - $allocated, 2)
                : round((float) ($item->vat_amount ?? 0), 2);
            if ($part < 0.01) {
                continue;
            }
            $allocated = round($allocated + $part, 2);
            $accountId = (int) ($item->accounting_account_id ?? 0);
            $lines[] = [
                'account_id' => $accountId > 0
                    ? self::validatedExpenseAccountId($expense, $accountId, null)
                    : self::expenseDebitAccountId($expense, null),
                'amount' => $part,
                'description' => 'جداسازی ارزش افزوده از '.($item->title ?: 'هزینه'),
            ];
        }

        if ($lines === []) {
            return [[
                'account_id' => self::expenseDebitAccountId($expense, null),
                'amount' => $vat,
                'description' => 'جداسازی ارزش افزوده از هزینه',
            ]];
        }

        return $lines;
    }

    protected static function validatedExpenseAccountId(Expense $expense, int $accountId, ?string $payrollType = null): int
    {
        $clone = clone $expense;
        $clone->accounting_account_id = $accountId;

        return self::expenseDebitAccountId($clone, $payrollType);
    }

    protected static function expenseDebitAccountId(Expense $expense, ?string $payrollType = null): int
    {
        $atelierId = (int) $expense->atelier_id;
        $linkedId = (int) ($expense->accounting_account_id ?? 0);
        if ($linkedId > 0 && Schema::hasColumn('expenses', 'accounting_account_id')) {
            $account = AccountingAccount::query()
                ->forAtelier($atelierId)
                ->where('id', $linkedId)
                ->first();
            if ($account && $account->is_active) {
                $code = (string) $account->code;
                if ($code === ChartOfAccountsSeeder::CODE_LOYALTY
                    || $code === ChartOfAccountsSeeder::CODE_INV_CATALOG
                    || trim((string) $account->name) === 'خرید کالا') {
                    // fallback
                } elseif ($account->kind === AccountingAccount::KIND_EXPENSE || strpos($code, '121') === 0) {
                    return (int) $account->id;
                }
            }
        }

        return AccountingLedger::mapped($atelierId, self::expenseDebitEventKey($expense, $payrollType));
    }

    protected static function expenseDebitEventKey(Expense $expense, ?string $payrollType = null): string
    {
        if (($expense->type ?? '') === 'سرمایه') {
            return 'expense.debit_capex';
        }

        $type = $payrollType;
        if ($type === null && Schema::hasTable('employee_payroll_payments')) {
            $type = EmployeePayrollPayment::query()
                ->where('expense_id', $expense->id)
                ->value('payment_type');
        }
        if (in_array($type, [EmployeePayrollPayment::TYPE_SALARY, EmployeePayrollPayment::TYPE_ADVANCE], true)) {
            return 'expense.debit_payroll';
        }

        $title = (string) ($expense->title ?? '');
        if ($title !== '' && preg_match('/پرداخت حقوق|مساعده/u', $title)) {
            return 'expense.debit_payroll';
        }

        return 'expense.debit_opex';
    }

    protected static function documentDate(Model $model): string
    {
        $raw = method_exists($model, 'getRawOriginal') ? $model->getRawOriginal('date') : null;

        return AccountingLedger::eventDate($raw ?: ($model->getAttributes()['date'] ?? null));
    }
}
