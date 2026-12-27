<?php

namespace App\Services;

use App\Models\DocumentPayment;
use App\Models\PurchaseDebtPayment;
use App\Models\UserShiksho;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

/**
 * لیست تراکنش‌های پرداخت بدهکار (وصول نسیه) و بستانکار (پرداخت فاکتور/هزینه ذینفع).
 * پرداخت‌های نسیه با settlement_batch_id به‌صورت یک رکورد تجمعی برمی‌گردند.
 */
class PartyPaymentTransactionService
{
    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public static function list(
        int $atelierId,
        string $side = 'all',
        ?string $phone = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        int $page = 1,
        int $perPage = 50
    ): array {
        $side = in_array($side, ['all', 'debtor', 'creditor'], true) ? $side : 'all';
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $phone = $phone ? trim($phone) : null;
        $fromGregorian = self::jalaliToGregorianYmd($fromDate);
        $toGregorian = self::jalaliToGregorianYmd($toDate);

        $rows = [];
        if ($side === 'all' || $side === 'debtor') {
            $rows = array_merge($rows, self::debtorTransactions($atelierId, $phone, $fromGregorian, $toGregorian));
        }
        if ($side === 'all' || $side === 'creditor') {
            $rows = array_merge($rows, self::creditorTransactions($atelierId, $phone, $fromGregorian, $toGregorian));
        }

        usort($rows, function (array $a, array $b) {
            $ta = (string) ($a['paid_at'] ?? '');
            $tb = (string) ($b['paid_at'] ?? '');
            if ($ta === $tb) {
                return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
            }

            return strcmp($tb, $ta);
        });

        $total = count($rows);
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return [
            'data' => array_values($slice),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => (int) max(1, (int) ceil($total / $perPage)),
                'side' => $side,
                'debtor_count' => count(array_filter($rows, fn ($r) => ($r['side'] ?? '') === 'debtor')),
                'creditor_count' => count(array_filter($rows, fn ($r) => ($r['side'] ?? '') === 'creditor')),
                'debtor_amount' => round(array_sum(array_map(
                    fn ($r) => ($r['side'] ?? '') === 'debtor' ? (float) ($r['amount'] ?? 0) : 0,
                    $rows
                )), 2),
                'creditor_amount' => round(array_sum(array_map(
                    fn ($r) => ($r['side'] ?? '') === 'creditor' ? (float) ($r['amount'] ?? 0) : 0,
                    $rows
                )), 2),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function debtorTransactions(
        int $atelierId,
        ?string $phone,
        ?string $fromDate,
        ?string $toDate
    ): array {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return [];
        }

        $with = ['purchase', 'shopAccount:id,name'];
        if (Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
            $with[] = 'cheque:id,cheque_number';
        }

        $query = PurchaseDebtPayment::query()
            ->with($with)
            ->whereHas('purchase', function ($q) use ($atelierId, $phone) {
                $q->forAtelier($atelierId)->where('payment_type', 'debt');
                if ($phone) {
                    $q->where('phone', $phone);
                }
            });

        if ($fromDate) {
            $query->whereDate('paid_at', '>=', $fromDate);
        }
        if ($toDate) {
            $query->whereDate('paid_at', '<=', $toDate);
        }

        $payments = $query
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $hasBatchColumn = Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id');
        $grouped = [];
        $singles = [];

        foreach ($payments as $payment) {
            $batchId = $hasBatchColumn ? trim((string) ($payment->settlement_batch_id ?? '')) : '';
            if ($batchId !== '') {
                $grouped[$batchId][] = $payment;
            } else {
                $singles[] = $payment;
            }
        }

        $rows = [];
        foreach ($grouped as $batchId => $batchRows) {
            $rows[] = self::formatDebtorGroup($batchId, $batchRows);
        }
        foreach ($singles as $payment) {
            $rows[] = self::formatDebtorSingle($payment);
        }

        $phones = array_values(array_unique(array_filter(array_map(
            fn ($row) => $row['phone'] ?? null,
            $rows
        ))));
        $names = self::customerNames($atelierId, $phones);
        foreach ($rows as &$row) {
            $p = $row['phone'] ?? null;
            if ($p && isset($names[$p])) {
                $row['party_name'] = $names[$p];
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param  list<PurchaseDebtPayment>  $rows
     * @return array<string, mixed>
     */
    protected static function formatDebtorGroup(string $batchId, array $rows): array
    {
        $cash = 0.0;
        $card = 0.0;
        $cheque = 0.0;
        $payrollDeduction = 0.0;
        $purchaseIds = [];
        $phone = '';
        $accountId = null;
        $accountName = null;
        $note = null;
        $chequeId = null;
        $chequeNumber = null;
        $paidAt = null;

        foreach ($rows as $payment) {
            $cash += (float) $payment->cash_amount;
            $card += (float) $payment->card_amount;
            $cheque += (float) ($payment->cheque_amount ?? 0);
            $payrollDeduction += (float) ($payment->payroll_deduction_amount ?? 0);
            $purchase = $payment->purchase;
            if ($purchase) {
                $purchaseIds[] = (int) $purchase->id;
                if ($phone === '') {
                    $phone = trim((string) ($purchase->phone ?? ''));
                }
            }
            if ($accountId === null && $payment->shop_account_id) {
                $accountId = (int) $payment->shop_account_id;
                $accountName = $payment->shopAccount?->name;
            }
            if ($note === null && $payment->note) {
                $note = (string) $payment->note;
            }
            if ($chequeId === null && $payment->cheque_id) {
                $chequeId = (int) $payment->cheque_id;
                $chequeNumber = $payment->cheque?->cheque_number;
            }
            if ($paidAt === null && $payment->paid_at) {
                $paidAt = $payment->paid_at;
            }
        }

        $purchaseIds = array_values(array_unique($purchaseIds));
        $cash = round($cash, 2);
        $card = round($card, 2);
        $cheque = round($cheque, 2);
        $payrollDeduction = round($payrollDeduction, 2);
        $amount = round($cash + $card + $cheque + $payrollDeduction, 2);
        $invoiceCount = count($purchaseIds);
        $isBatch = $invoiceCount > 1;

        return self::row(
            id: 'debtor_batch_'.$batchId,
            side: 'debtor',
            method: self::methodFromAmounts($cash, $card, $cheque, $payrollDeduction),
            amount: $amount,
            cash: $cash,
            card: $card,
            cheque: $cheque,
            paidAt: $paidAt,
            phone: $phone !== '' ? $phone : null,
            partyName: null,
            title: $isBatch
                ? 'پرداخت تجمعی '.$invoiceCount.' فاکتور نسیه'
                : 'پرداخت فاکتور نسیه #'.($purchaseIds[0] ?? ''),
            invoiceCount: $invoiceCount,
            purchaseIds: $purchaseIds,
            documentIds: [],
            settlementBatchId: $batchId,
            shopAccountId: $accountId,
            shopAccountName: $accountName,
            chequeId: $chequeId,
            chequeNumber: $chequeNumber ? (string) $chequeNumber : null,
            note: $note,
            href: $phone !== '' ? '/admin/purchas/customer/'.$phone : '/admin/purchase-debts',
            isBatch: $isBatch
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected static function formatDebtorSingle(PurchaseDebtPayment $payment): array
    {
        $purchase = $payment->purchase;
        $cash = round((float) $payment->cash_amount, 2);
        $card = round((float) $payment->card_amount, 2);
        $cheque = round((float) ($payment->cheque_amount ?? 0), 2);
        $payrollDeduction = round((float) ($payment->payroll_deduction_amount ?? 0), 2);
        $amount = round($cash + $card + $cheque + $payrollDeduction, 2);
        $phone = trim((string) ($purchase->phone ?? ''));
        $purchaseId = $purchase ? (int) $purchase->id : 0;

        return self::row(
            id: 'debtor_pay_'.$payment->id,
            side: 'debtor',
            method: self::methodFromAmounts($cash, $card, $cheque, $payrollDeduction),
            amount: $amount,
            cash: $cash,
            card: $card,
            cheque: $cheque,
            paidAt: $payment->paid_at,
            phone: $phone !== '' ? $phone : null,
            partyName: null,
            title: 'پرداخت فاکتور نسیه'.($purchaseId > 0 ? ' #'.$purchaseId : ''),
            invoiceCount: $purchaseId > 0 ? 1 : 0,
            purchaseIds: $purchaseId > 0 ? [$purchaseId] : [],
            documentIds: [],
            settlementBatchId: null,
            shopAccountId: $payment->shop_account_id ? (int) $payment->shop_account_id : null,
            shopAccountName: $payment->shopAccount?->name,
            chequeId: $payment->cheque_id ? (int) $payment->cheque_id : null,
            chequeNumber: $payment->cheque?->cheque_number ? (string) $payment->cheque->cheque_number : null,
            note: $payment->note ? (string) $payment->note : null,
            href: $phone !== '' ? '/admin/purchas/customer/'.$phone : '/admin/purchase-debts',
            isBatch: false
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function creditorTransactions(
        int $atelierId,
        ?string $phone,
        ?string $fromDate,
        ?string $toDate
    ): array {
        if (! Schema::hasTable('document_payments')) {
            return [];
        }

        $query = DocumentPayment::query()
            ->with([
                'invoice:id,title,date,beneficiary_id,user_name,atelier_id',
                'invoice.beneficiary:id,phone,name',
                'expense:id,title,date,beneficiary_id,user_name,atelier_id,type',
                'expense.beneficiary:id,phone,name',
                'shopAccount:id,name',
                'cheque:id,cheque_number',
            ])
            ->where('atelier_id', $atelierId)
            ->where('settled', true)
            ->where(function ($q) {
                // پرداخت از حساب / چک / اعتبار ظهرنویسی
                $q->whereIn('method', [
                    DocumentPayment::METHOD_ACCOUNT,
                    DocumentPayment::METHOD_CHEQUE,
                    DocumentPayment::METHOD_ADVANCE,
                ])->orWhere(function ($credit) {
                    // تسویه نسیه ذینفع از حساب: method می‌ماند credit ولی shop_account_id ست می‌شود
                    $credit->where('method', DocumentPayment::METHOD_CREDIT)
                        ->whereNotNull('shop_account_id');
                });
            });

        if ($fromDate || $toDate) {
            $query->where(function ($q) use ($fromDate, $toDate) {
                $q->where(function ($inner) use ($fromDate, $toDate) {
                    $inner->whereIn('method', [DocumentPayment::METHOD_ACCOUNT, DocumentPayment::METHOD_ADVANCE]);
                    if ($fromDate) {
                        $inner->whereDate('created_at', '>=', $fromDate);
                    }
                    if ($toDate) {
                        $inner->whereDate('created_at', '<=', $toDate);
                    }
                })->orWhere(function ($inner) use ($fromDate, $toDate) {
                    $inner->where('method', DocumentPayment::METHOD_CREDIT)
                        ->whereNotNull('shop_account_id');
                    if ($fromDate) {
                        $inner->whereDate('updated_at', '>=', $fromDate);
                    }
                    if ($toDate) {
                        $inner->whereDate('updated_at', '<=', $toDate);
                    }
                })->orWhere(function ($inner) use ($fromDate, $toDate) {
                    $inner->where('method', DocumentPayment::METHOD_CHEQUE);
                    if ($fromDate) {
                        $inner->whereDate('updated_at', '>=', $fromDate);
                    }
                    if ($toDate) {
                        $inner->whereDate('updated_at', '<=', $toDate);
                    }
                });
            });
        }

        $payments = $query
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $hasBatchColumn = Schema::hasColumn('document_payments', 'settlement_batch_id');
        $grouped = [];
        $singles = [];

        foreach ($payments as $payment) {
            if ($phone) {
                $doc = $payment->invoice ?: $payment->expense;
                $beneficiary = $doc && $doc->relationLoaded('beneficiary') ? $doc->beneficiary : null;
                $partyPhone = trim((string) ($beneficiary->phone ?? ''));
                if ($partyPhone !== $phone) {
                    continue;
                }
            }

            $batchId = $hasBatchColumn ? trim((string) ($payment->settlement_batch_id ?? '')) : '';
            if ($batchId !== '') {
                $grouped[$batchId][] = $payment;
            } else {
                $singles[] = $payment;
            }
        }

        $rows = [];
        foreach ($grouped as $batchId => $batchRows) {
            $rows[] = self::formatCreditorGroup($batchId, $batchRows);
        }
        foreach ($singles as $payment) {
            $formatted = self::formatCreditorSingle($payment);
            if ($formatted !== null) {
                $rows[] = $formatted;
            }
        }

        return $rows;
    }

    /**
     * @param  list<DocumentPayment>  $rows
     * @return array<string, mixed>
     */
    protected static function formatCreditorGroup(string $batchId, array $rows): array
    {
        $amount = 0.0;
        $documentIds = [];
        $phone = null;
        $partyName = null;
        $accountId = null;
        $accountName = null;
        $chequeId = null;
        $chequeNumber = null;
        $paidAt = null;
        $method = 'cash';
        $href = '/admin/beneficiaries';

        foreach ($rows as $payment) {
            $amount += (float) $payment->amount;
            $doc = $payment->invoice ?: $payment->expense;
            if ($payment->invoice_id) {
                $documentIds[] = (int) $payment->invoice_id;
                $href = '/admin/beneficiaries';
            } elseif ($payment->expense_id) {
                $documentIds[] = (int) $payment->expense_id;
            }

            if ($doc) {
                $beneficiary = $doc->relationLoaded('beneficiary') ? $doc->beneficiary : null;
                if ($phone === null) {
                    $partyPhone = trim((string) ($beneficiary->phone ?? ''));
                    $phone = $partyPhone !== '' ? $partyPhone : null;
                }
                if ($partyName === null) {
                    $name = trim((string) ($beneficiary->name ?? ''));
                    if ($name === '') {
                        $name = trim((string) ($doc->user_name ?? ''));
                    }
                    $partyName = $name !== '' ? $name : null;
                }
            }

            if ($accountId === null && $payment->shop_account_id) {
                $accountId = (int) $payment->shop_account_id;
                $accountName = $payment->shopAccount?->name;
            }
            if ($chequeId === null && $payment->cheque_id) {
                $chequeId = (int) $payment->cheque_id;
                $chequeNumber = $payment->cheque?->cheque_number
                    ? (string) $payment->cheque->cheque_number
                    : null;
            }

            $rowPaidAt = $payment->method === DocumentPayment::METHOD_CREDIT
                ? ($payment->updated_at ?: $payment->created_at)
                : $payment->created_at;
            if ($payment->method === DocumentPayment::METHOD_CHEQUE && $payment->cheque) {
                $rowPaidAt = $payment->cheque->cleared_at
                    ?: ($payment->cheque->transferred_at ?: $payment->updated_at);
            }
            if ($paidAt === null && $rowPaidAt) {
                $paidAt = $rowPaidAt;
            }

            if ($payment->method === DocumentPayment::METHOD_CHEQUE) {
                $method = 'cheque';
            } elseif ($payment->method === DocumentPayment::METHOD_ADVANCE) {
                $method = 'advance';
            }
        }

        $documentIds = array_values(array_unique($documentIds));
        $amount = round($amount, 2);
        $invoiceCount = count($documentIds);
        $isBatch = $invoiceCount > 1;
        $isCheque = $method === 'cheque';
        $isAdvance = $method === 'advance';

        return self::row(
            id: 'creditor_batch_'.$batchId,
            side: 'creditor',
            method: $method,
            amount: $amount,
            cash: $isCheque || $isAdvance ? 0.0 : $amount,
            card: 0.0,
            cheque: $isCheque ? $amount : 0.0,
            paidAt: $paidAt,
            phone: $phone,
            partyName: $partyName,
            title: $isBatch
                ? 'پرداخت تجمعی '.$invoiceCount.' فاکتور بستانکار'
                : 'پرداخت فاکتور بستانکار #'.($documentIds[0] ?? ''),
            invoiceCount: $invoiceCount,
            purchaseIds: [],
            documentIds: $documentIds,
            settlementBatchId: $batchId,
            shopAccountId: $accountId,
            shopAccountName: $accountName,
            chequeId: $chequeId,
            chequeNumber: $chequeNumber,
            note: $isBatch ? 'فاکتورها: '.implode('، ', array_map(fn ($id) => '#'.$id, $documentIds)) : null,
            href: $href,
            isBatch: $isBatch
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function formatCreditorSingle(DocumentPayment $payment): ?array
    {
        $doc = $payment->invoice ?: $payment->expense;
        if (! $doc) {
            return null;
        }

        $beneficiary = $doc->relationLoaded('beneficiary') ? $doc->beneficiary : null;
        $partyPhone = trim((string) ($beneficiary->phone ?? ''));
        $partyName = trim((string) ($beneficiary->name ?? ''));
        if ($partyName === '') {
            $partyName = trim((string) ($doc->user_name ?? ''));
        }

        $amount = round((float) $payment->amount, 2);
        if ($amount < 0.01) {
            return null;
        }

        $isCheque = $payment->method === DocumentPayment::METHOD_CHEQUE;
        $isAdvance = $payment->method === DocumentPayment::METHOD_ADVANCE;
        $paidAt = $payment->method === DocumentPayment::METHOD_CREDIT
            ? ($payment->updated_at ?: $payment->created_at)
            : $payment->created_at;
        if ($isCheque && $payment->cheque) {
            $paidAt = $payment->cheque->cleared_at
                ?: ($payment->cheque->transferred_at ?: $payment->updated_at);
        }

        $docLabel = $payment->invoice_id
            ? 'فاکتور خرید #'.$payment->invoice_id
            : 'هزینه #'.$payment->expense_id;
        $docTitle = trim((string) ($doc->title ?? ''));

        return self::row(
            id: 'creditor_pay_'.$payment->id,
            side: 'creditor',
            method: $isCheque ? 'cheque' : ($isAdvance ? 'advance' : 'cash'),
            amount: $amount,
            cash: $isCheque || $isAdvance ? 0.0 : $amount,
            card: 0.0,
            cheque: $isCheque ? $amount : 0.0,
            paidAt: $paidAt,
            phone: $partyPhone !== '' ? $partyPhone : null,
            partyName: $partyName !== '' ? $partyName : null,
            title: 'پرداخت '.$docLabel.($docTitle !== '' ? ' — '.$docTitle : ''),
            invoiceCount: 1,
            purchaseIds: [],
            documentIds: $payment->invoice_id
                ? [(int) $payment->invoice_id]
                : [(int) $payment->expense_id],
            settlementBatchId: null,
            shopAccountId: $payment->shop_account_id ? (int) $payment->shop_account_id : null,
            shopAccountName: $payment->shopAccount?->name,
            chequeId: $payment->cheque_id ? (int) $payment->cheque_id : null,
            chequeNumber: $payment->cheque?->cheque_number
                ? (string) $payment->cheque->cheque_number
                : null,
            note: null,
            href: $payment->invoice_id
                ? '/admin/beneficiaries'
                : '/admin/expenses',
            isBatch: false
        );
    }

    /**
     * @param  list<int>  $purchaseIds
     * @param  list<int>  $documentIds
     * @return array<string, mixed>
     */
    protected static function row(
        string $id,
        string $side,
        string $method,
        float $amount,
        float $cash,
        float $card,
        float $cheque,
        $paidAt,
        ?string $phone,
        ?string $partyName,
        string $title,
        int $invoiceCount,
        array $purchaseIds,
        array $documentIds,
        ?string $settlementBatchId,
        ?int $shopAccountId,
        ?string $shopAccountName,
        ?int $chequeId,
        ?string $chequeNumber,
        ?string $note,
        ?string $href,
        bool $isBatch
    ): array {
        $carbon = null;
        if ($paidAt instanceof Carbon) {
            $carbon = $paidAt->copy()->setTimezone('Asia/Tehran');
        } elseif (is_string($paidAt) && $paidAt !== '') {
            try {
                $carbon = Carbon::parse($paidAt, 'Asia/Tehran');
            } catch (\Throwable $e) {
                $carbon = null;
            }
        }

        return [
            'id' => $id,
            'side' => $side,
            'side_label' => $side === 'creditor' ? 'بستانکار' : 'بدهکار',
            'method' => $method,
            'method_label' => self::methodLabel($method),
            'amount' => round($amount, 2),
            'cash_amount' => round($cash, 2),
            'card_amount' => round($card, 2),
            'cheque_amount' => round($cheque, 2),
            'paid_at' => $carbon ? $carbon->toDateTimeString() : null,
            'paid_at_jalali' => $carbon ? Jalalian::fromCarbon($carbon)->format('Y/m/d H:i') : null,
            'phone' => $phone,
            'party_name' => $partyName,
            'title' => $title,
            'invoice_count' => $invoiceCount,
            'purchase_ids' => $purchaseIds,
            'document_ids' => $documentIds,
            'settlement_batch_id' => $settlementBatchId,
            'is_batch' => $isBatch,
            'shop_account_id' => $shopAccountId,
            'shop_account_name' => $shopAccountName,
            'cheque_id' => $chequeId,
            'cheque_number' => $chequeNumber,
            'note' => $note,
            'href' => $href,
        ];
    }

    protected static function methodFromAmounts(float $cash, float $card, float $cheque, float $payrollDeduction = 0.0): string
    {
        if ($payrollDeduction >= 0.01 && $cash < 0.01 && $card < 0.01 && $cheque < 0.01) {
            return 'payroll_deduction';
        }
        if ($cheque >= 0.01 && $cash < 0.01 && $card < 0.01) {
            return 'cheque';
        }
        if ($card >= 0.01 && $cash >= 0.01) {
            return 'mixed';
        }
        if ($card >= 0.01) {
            return 'card';
        }

        return 'cash';
    }

    protected static function methodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'نقد',
            'card' => 'کارت',
            'mixed' => 'ترکیبی',
            'cheque' => 'چک',
            'payroll_deduction' => 'کسر از حقوق',
            'advance' => 'اعتبار ظهرنویسی',
            default => $method,
        };
    }

    /**
     * ورودی فرانت معمولاً شمسی Y-m-d است؛ برای whereDate به میلادی تبدیل می‌شود.
     */
    protected static function jalaliToGregorianYmd(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        $raw = str_replace('/', '-', $raw);
        if (! preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        try {
            if ($year >= 1200 && $year <= 1600) {
                return Jalalian::fromFormat('Y-m-d', sprintf('%04d-%02d-%02d', $year, $month, $day))
                    ->toCarbon()
                    ->format('Y-m-d');
            }

            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, string>
     */
    protected static function customerNames(int $atelierId, array $phones): array
    {
        $phones = array_values(array_unique(array_filter($phones)));
        if ($phones === [] || ! Schema::hasTable('user_shiksho') || ! Schema::hasColumn('user_shiksho', 'name')) {
            return [];
        }

        return UserShiksho::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('phone', $phones)
            ->whereNotNull('name')
            ->where('name', '!=', '')
            ->pluck('name', 'phone')
            ->all();
    }
}
