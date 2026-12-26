<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\Cheque;
use App\Models\ConsumableMaterialLot;
use App\Models\DocumentPayment;
use App\Models\EmployeePayrollPayment;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\RawMaterialLot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DocumentKindTransferService
{
    /**
     * فاکتور خرید را به هزینه تبدیل می‌کند. اگر انبار مصرف شده باشد، انتقال متوقف می‌شود.
     */
    public function invoiceToExpense(Invoice $invoice): Expense
    {
        $this->assertInvoiceConvertible($invoice);

        return DB::transaction(function () use ($invoice) {
            $invoice->loadMissing(['items', 'payments', 'rawMaterialLots', 'consumableMaterialLots']);
            $this->reverseInvoiceStock($invoice);

            $atelierId = (int) $invoice->atelier_id;
            $headerAccountId = $this->defaultAccountId($atelierId, false);
            $fields = [
                'atelier_id' => $atelierId,
                'title' => $invoice->title ?: ('فاکتور #'.$invoice->id),
                'amount' => $invoice->amount,
                'date' => $invoice->getRawOriginal('date') ?: $invoice->getAttributes()['date'],
                'user_name' => $invoice->user_name,
                'type' => 'جاری',
                'beneficiary_id' => $invoice->beneficiary_id,
                'shop_account_id' => $invoice->shop_account_id,
                'payment_method' => $invoice->payment_method,
                'payment_status' => $invoice->payment_status,
                'paid_at' => $invoice->getRawOriginal('paid_at'),
                'cheque_id' => $invoice->cheque_id,
                'vat_mode' => $invoice->vat_mode,
                'vat_percent' => $invoice->vat_percent,
                'vat_amount' => $invoice->vat_amount,
            ];
            if (Schema::hasColumn('expenses', 'description')) {
                $fields['description'] = $invoice->description;
            }
            if (Schema::hasColumn('expenses', 'discount_amount')) {
                $fields['discount_amount'] = $invoice->discount_amount ?? 0;
            }
            if (Schema::hasColumn('expenses', 'accounting_account_id')) {
                $fields['accounting_account_id'] = $headerAccountId;
            }
            if (Schema::hasColumn('expenses', 'image_path') && $invoice->image_path) {
                $fields['image_path'] = $invoice->image_path;
            }

            AccountingDocumentPoster::reverseInvoice($invoice);

            $expense = Expense::create($fields);
            $this->copyInvoiceItemsToExpense($invoice, $expense, $atelierId);
            $this->relinkPaymentsAndCheques('invoice', (int) $invoice->id, 'expense', (int) $expense->id);

            $invoice->items()->delete();
            $invoice->delete();

            AccountingDocumentPoster::syncExpense($expense->fresh(['payments', 'items', 'accountingAccount']));

            return $expense->fresh(['items', 'payments', 'shopAccount', 'accountingAccount']);
        });
    }

    /**
     * هزینه را به فاکتور خرید تبدیل می‌کند. موجودی انبار ساخته نمی‌شود؛ ردیف‌ها هزینه یا سرمایه می‌مانند.
     */
    public function expenseToInvoice(Expense $expense): Invoice
    {
        $this->assertExpenseConvertible($expense);

        return DB::transaction(function () use ($expense) {
            $expense->loadMissing(['items', 'payments']);
            $atelierId = (int) $expense->atelier_id;
            $isCapital = ($expense->type ?? '') === 'سرمایه';
            $fields = [
                'atelier_id' => $atelierId,
                'title' => $expense->title ?: ('هزینه #'.$expense->id),
                'amount' => $expense->amount,
                'date' => $expense->getRawOriginal('date') ?: $expense->getAttributes()['date'],
                'user_name' => $expense->user_name,
                'beneficiary_id' => $expense->beneficiary_id,
                'shop_account_id' => $expense->shop_account_id,
                'payment_method' => $expense->payment_method,
                'payment_status' => $expense->payment_status,
                'paid_at' => $expense->getRawOriginal('paid_at'),
                'cheque_id' => $expense->cheque_id,
                'vat_mode' => $expense->vat_mode,
                'vat_percent' => $expense->vat_percent,
                'vat_amount' => $expense->vat_amount,
            ];
            if (Schema::hasColumn('invoices', 'description')) {
                $fields['description'] = $expense->description ?? $expense->title;
            }
            if (Schema::hasColumn('invoices', 'discount_amount')) {
                $fields['discount_amount'] = $expense->discount_amount ?? 0;
            }
            if (Schema::hasColumn('invoices', 'image_path') && ($expense->image_path ?? null)) {
                $fields['image_path'] = $expense->image_path;
            }
            if (Schema::hasColumn('invoices', 'stock_target')) {
                $fields['stock_target'] = null;
            }

            AccountingDocumentPoster::reverseExpense($expense);

            $invoice = Invoice::create($fields);
            $this->copyExpenseItemsToInvoice($expense, $invoice, $isCapital);
            $this->relinkPaymentsAndCheques('expense', (int) $expense->id, 'invoice', (int) $invoice->id);

            if (Schema::hasTable('expense_items')) {
                $expense->items()->delete();
            }
            $expense->delete();

            AccountingDocumentPoster::syncInvoice($invoice->fresh(['payments', 'items', 'rawMaterialLots']));

            return $invoice->fresh(['items', 'payments', 'shopAccount']);
        });
    }

    protected function assertInvoiceConvertible(Invoice $invoice): void
    {
        $cleared = Cheque::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', Cheque::STATUS_CLEARED)
            ->exists();
        if ($cleared) {
            throw new RuntimeException('این فاکتور چک وصول‌شده دارد و قابل انتقال به هزینه نیست.');
        }

        if (Schema::hasTable('raw_material_lots')) {
            $touched = RawMaterialLot::query()
                ->where('invoice_id', $invoice->id)
                ->get()
                ->contains(fn (RawMaterialLot $lot) => ! $lot->isUntouched());
            if ($touched) {
                throw new RuntimeException('بخشی از مواد اولیه این فاکتور مصرف شده؛ اول موجودی را برگردانید.');
            }
        }
        if (Schema::hasTable('consumable_material_lots')) {
            $touched = ConsumableMaterialLot::query()
                ->where('invoice_id', $invoice->id)
                ->get()
                ->contains(fn (ConsumableMaterialLot $lot) => ! $lot->isUntouched());
            if ($touched) {
                throw new RuntimeException('بخشی از مواد مصرفی این فاکتور برداشت شده؛ اول موجودی را برگردانید.');
            }
        }
    }

    protected function assertExpenseConvertible(Expense $expense): void
    {
        if (! empty($expense->credit_source)) {
            throw new RuntimeException('هزینه ناشی از اعتبار مشتری قابل انتقال به فاکتور نیست.');
        }
        if (Schema::hasTable('employee_payroll_payments')) {
            $payroll = EmployeePayrollPayment::query()->where('expense_id', $expense->id)->exists();
            if ($payroll) {
                throw new RuntimeException('هزینه حقوق قابل انتقال به فاکتور نیست.');
            }
        }
        $cleared = Cheque::query()
            ->where('expense_id', $expense->id)
            ->where('status', Cheque::STATUS_CLEARED)
            ->exists();
        if ($cleared) {
            throw new RuntimeException('این هزینه چک وصول‌شده دارد و قابل انتقال به فاکتور نیست.');
        }
    }

    protected function reverseInvoiceStock(Invoice $invoice): void
    {
        $invoice->loadMissing('items');
        if (Schema::hasTable('raw_material_lots')) {
            foreach ($invoice->rawMaterialLots as $lot) {
                $lot->delete();
            }
        }
        if (Schema::hasTable('consumable_material_lots')) {
            foreach ($invoice->consumableMaterialLots as $lot) {
                $lot->delete();
            }
        }

        $previous = $invoice->items;
        $hasProduct = $previous->contains(function (InvoiceItem $item) use ($invoice) {
            return $item->resolvedStockTarget((string) ($invoice->stock_target ?? '')) === InvoiceItem::STOCK_PRODUCT;
        });
        if ($hasProduct) {
            app(ProductInvoiceSyncService::class)->syncFromInvoice($invoice, [], $previous);
        }
    }

    protected function copyInvoiceItemsToExpense(Invoice $invoice, Expense $expense, int $atelierId): void
    {
        if (! Schema::hasTable('expense_items') || $invoice->items->isEmpty()) {
            return;
        }

        $invoiceTarget = (string) ($invoice->stock_target ?? '');
        $sort = 0;
        $firstAccount = null;
        $hasCapital = false;
        $hasOpex = false;
        foreach ($invoice->items as $item) {
            $kind = $item->postingKind($invoiceTarget !== '' ? $invoiceTarget : null);
            $isCapital = $kind === InvoiceItem::STOCK_CAPITAL;
            $accountId = $this->defaultAccountId($atelierId, $isCapital);
            if ($firstAccount === null) {
                $firstAccount = $accountId;
            }
            $hasCapital = $hasCapital || $isCapital;
            $hasOpex = $hasOpex || ! $isCapital;
            ExpenseItem::create([
                'expense_id' => $expense->id,
                'title' => $item->title,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'unit_type' => $item->unit_type,
                'total' => $item->total,
                'vat_mode' => $item->vat_mode ?: 'none',
                'vat_percent' => $item->vat_percent,
                'vat_amount' => $item->vat_amount ?? 0,
                'discount_amount' => $item->discount_amount ?? 0,
                'accounting_account_id' => $accountId,
                'sort_order' => $sort++,
            ]);
        }

        $expense->update([
            'amount' => $expense->itemsSum(),
            'accounting_account_id' => $firstAccount,
            'type' => $hasCapital && ! $hasOpex ? 'سرمایه' : 'جاری',
        ]);
    }

    protected function copyExpenseItemsToInvoice(Expense $expense, Invoice $invoice, bool $headerCapital): void
    {
        if (! Schema::hasTable('invoice_items')) {
            return;
        }

        $items = Schema::hasTable('expense_items') ? $expense->items : collect();
        if ($items->isEmpty()) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'title' => $expense->title ?: 'هزینه',
                'unit_price' => $expense->amount,
                'quantity' => 1,
                'total' => $expense->amount,
                'vat_mode' => $expense->vat_mode ?: 'none',
                'vat_percent' => $expense->vat_percent,
                'vat_amount' => $expense->vat_amount ?? 0,
                'discount_amount' => $expense->discount_amount ?? 0,
                'stock_target' => $headerCapital ? InvoiceItem::STOCK_CAPITAL : InvoiceItem::STOCK_EXPENSE,
                'sort_order' => 0,
            ]);

            return;
        }

        $sort = 0;
        foreach ($items as $item) {
            $code = '';
            if ($item->accounting_account_id) {
                $code = (string) AccountingAccount::query()->where('id', $item->accounting_account_id)->value('code');
            }
            $capital = strpos($code, '121') === 0 || $headerCapital;
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'title' => $item->title,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'unit_type' => $item->unit_type,
                'total' => $item->total,
                'vat_mode' => $item->vat_mode ?: 'none',
                'vat_percent' => $item->vat_percent,
                'vat_amount' => $item->vat_amount ?? 0,
                'discount_amount' => $item->discount_amount ?? 0,
                'stock_target' => $capital ? InvoiceItem::STOCK_CAPITAL : InvoiceItem::STOCK_EXPENSE,
                'sort_order' => $sort++,
            ]);
        }
        $invoice->update(['amount' => $invoice->itemsSum()]);
    }

    protected function relinkPaymentsAndCheques(string $from, int $fromId, string $to, int $toId): void
    {
        $fromCol = $from.'_id';
        $toCol = $to.'_id';
        if (Schema::hasTable('document_payments')) {
            DocumentPayment::query()->where($fromCol, $fromId)->update([
                $fromCol => null,
                $toCol => $toId,
            ]);
        }
        Cheque::query()->where($fromCol, $fromId)->update([
            $fromCol => null,
            $toCol => $toId,
        ]);
    }

    protected function defaultAccountId(int $atelierId, bool $capital): ?int
    {
        ChartOfAccountsSeeder::ensureForAtelier($atelierId);
        $code = $capital ? ChartOfAccountsSeeder::CODE_CAPEX : ChartOfAccountsSeeder::CODE_EXPENSE;
        $account = AccountingAccount::query()
            ->forAtelier($atelierId)
            ->where('code', $code)
            ->where('is_active', 1)
            ->orderByDesc('id')
            ->first();

        return $account ? (int) $account->id : null;
    }
}
