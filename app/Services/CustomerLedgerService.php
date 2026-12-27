<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Purchase;
use App\Models\PurchaseItemReturn;
use App\Models\UserShiksho;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * گردش مالی کامل یک شخص (مشتری / ذینفع) در یک فروشگاه:
 *  - فروش به او: اگر مانده داشته باشد «بدهکار» است (او به فروشگاه بدهکار است)
 *  - برگشت فروش: رویداد جدا در تاریخ برگشت؛ مبلغ فروش اصلی روی فاکتور می‌ماند
 *  - فاکتور و هزینهٔ ثبت‌شده به نام او: اگر پرداخت‌نشده باشد «بستانکار» است (فروشگاه به او بدهکار است)
 */
class CustomerLedgerService
{
    public const SIDE_DEBTOR = 'debtor';

    public const SIDE_CREDITOR = 'creditor';

    public const SIDE_SETTLED = 'settled';

    /**
     * @param  Collection<int, Purchase>  $purchases  فروش‌های این شخص (با purchasedProducts.product)
     * @return array{entries: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public static function build(int $atelierId, Collection $purchases, ?UserShiksho $person): array
    {
        $entries = [];
        $grossSales = 0.0;
        $returnsTotal = 0.0;

        foreach ($purchases as $purchase) {
            $purchase->loadMissing(self::saleRelations());
            $snapshot = PurchaseSaleSnapshot::forPurchase($purchase);
            $original = round((float) $snapshot['original_sales'], 2);
            $returned = round((float) $snapshot['returned_sales'], 2);
            $remaining = self::saleRemaining($purchase);
            $grossSales += $original;
            $returnsTotal += $returned;

            $entries[] = [
                'key' => 'sale-'.$purchase->id,
                'type' => 'sale',
                'id' => (int) $purchase->id,
                'purchase_id' => (int) $purchase->id,
                'date' => $purchase->created_at,
                'sort_at' => (string) $purchase->getRawOriginal('created_at'),
                'description' => self::saleItems($purchase),
                'payment_type' => $purchase->payment_type,
                'amount' => $original,
                'debtor_amount' => $remaining,
                'creditor_amount' => 0.0,
                'side' => $remaining > 0.009 ? self::SIDE_DEBTOR : self::SIDE_SETTLED,
                'status_label' => self::saleStatusLabel($remaining, $returned, (float) $snapshot['remaining_sales']),
            ];

            foreach (self::groupedReturns($purchase) as $group) {
                $entries[] = $group;
            }
        }

        if ($person) {
            foreach (['invoice' => Invoice::class, 'expense' => Expense::class] as $type => $modelClass) {
                $table = $type === 'invoice' ? 'invoices' : 'expenses';
                if (! ShopBeneficiaryService::supports($table)) {
                    continue;
                }
                $rows = $modelClass::query()
                    ->where('atelier_id', $atelierId)
                    ->where('beneficiary_id', $person->id)
                    ->get();
                foreach ($rows as $doc) {
                    $remaining = self::documentRemaining($doc);
                    $entries[] = [
                        'key' => $type.'-'.$doc->id,
                        'type' => $type,
                        'id' => (int) $doc->id,
                        'purchase_id' => null,
                        'date' => $doc->date,
                        'sort_at' => (string) ($doc->getRawOriginal('created_at') ?: $doc->getRawOriginal('date')),
                        'description' => (string) ($doc->title ?? ''),
                        'payment_type' => null,
                        'amount' => round((float) $doc->amount, 2),
                        'debtor_amount' => 0.0,
                        'creditor_amount' => $remaining,
                        'side' => $remaining > 0.009 ? self::SIDE_CREDITOR : self::SIDE_SETTLED,
                        'status_label' => $remaining > 0.009 ? 'بستانکار' : 'تسویه‌شده',
                    ];
                }
            }
        }

        usort($entries, function (array $a, array $b) {
            $cmp = strcmp($b['sort_at'], $a['sort_at']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $typeOrder = ['sale_return' => 2, 'sale' => 1, 'invoice' => 0, 'expense' => 0];

            return ($typeOrder[$b['type']] ?? 0) <=> ($typeOrder[$a['type']] ?? 0)
                ?: ($b['id'] <=> $a['id']);
        });

        $docsTotal = 0.0;
        $debtor = 0.0;
        $creditor = 0.0;
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'sale' && $entry['type'] !== 'sale_return') {
                $docsTotal += $entry['amount'];
            }
            $debtor += $entry['debtor_amount'];
            $creditor += $entry['creditor_amount'];
        }
        $net = round($debtor - $creditor, 2);
        $netSales = max(0.0, round($grossSales - $returnsTotal, 2));

        return [
            'entries' => $entries,
            'summary' => [
                'sales_total' => $netSales,
                'gross_sales_total' => round($grossSales, 2),
                'returns_total' => round($returnsTotal, 2),
                'documents_total' => round($docsTotal, 2),
                'debtor_total' => round($debtor, 2),
                'creditor_total' => round($creditor, 2),
                'net' => $net,
                'net_side' => $net > 0.009 ? self::SIDE_DEBTOR : ($net < -0.009 ? self::SIDE_CREDITOR : self::SIDE_SETTLED),
            ],
        ];
    }

    /** @return array<int, string> */
    protected static function saleRelations(): array
    {
        $relations = ['purchasedProducts.product', 'purchasedProducts.producedGood', 'purchasedProducts.rawMaterial'];
        if (Schema::hasTable('purchase_item_returns')) {
            $relations[] = 'itemReturns.product';
            $relations[] = 'itemReturns.producedGood';
            $relations[] = 'itemReturns.rawMaterial';
        }

        return $relations;
    }

    /** مانده‌ای که مشتری هنوز بابت این فروش نپرداخته */
    protected static function saleRemaining(Purchase $purchase): float
    {
        try {
            if ($purchase->isDebt()) {
                return round($purchase->outstandingDebtAmount(), 2);
            }
            if ($purchase->isInstallment()) {
                return max(0.0, round($purchase->unpaidInstallmentsSum(), 2));
            }
            if ($purchase->isCheque()) {
                return round($purchase->outstandingChequeAmount(), 2);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return 0.0;
    }

    protected static function saleStatusLabel(float $remaining, float $returned, float $remainingSales): string
    {
        if ($remaining > 0.009) {
            return $returned >= 0.01 ? 'بدهکار · برگشت جزئی' : 'بدهکار';
        }
        if ($returned >= 0.01 && $remainingSales <= 0.02) {
            return 'برگشت کامل';
        }
        if ($returned >= 0.01) {
            return 'برگشت جزئی';
        }

        return 'تسویه‌شده';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function groupedReturns(Purchase $purchase): array
    {
        if (! Schema::hasTable('purchase_item_returns') || ! $purchase->relationLoaded('itemReturns')) {
            return [];
        }

        $groups = [];
        foreach ($purchase->itemReturns as $row) {
            if (! $row instanceof PurchaseItemReturn) {
                continue;
            }
            $raw = (string) ($row->getRawOriginal('created_at') ?: '');
            $groupKey = $raw !== '' ? substr($raw, 0, 19) : ('id-'.$row->id);
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'raw' => $raw,
                    'date' => $row->created_at,
                    'amount' => 0.0,
                    'ids' => [],
                    'labels' => [],
                ];
            }
            $groups[$groupKey]['amount'] += (float) $row->return_sale_total;
            $groups[$groupKey]['ids'][] = (int) $row->id;
            $name = trim($row->itemName());
            $qty = (float) $row->quantity;
            if ($name !== '') {
                $groups[$groupKey]['labels'][] = $qty > 1
                    ? $name.' × '.rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.')
                    : $name;
            }
        }

        $entries = [];
        foreach ($groups as $groupKey => $group) {
            $amount = round((float) $group['amount'], 2);
            if ($amount < 0.01) {
                continue;
            }
            $ids = $group['ids'];
            $entries[] = [
                'key' => 'sale-return-'.$purchase->id.'-'.$groupKey,
                'type' => 'sale_return',
                'id' => (int) $purchase->id,
                'purchase_id' => (int) $purchase->id,
                'return_ids' => $ids,
                'date' => $group['date'],
                'sort_at' => (string) $group['raw'],
                'description' => 'برگشت فروش #'.$purchase->id.($group['labels'] !== [] ? ' · '.implode('، ', $group['labels']) : ''),
                'payment_type' => $purchase->payment_type,
                'amount' => $amount,
                'debtor_amount' => 0.0,
                'creditor_amount' => 0.0,
                'side' => self::SIDE_SETTLED,
                'status_label' => 'برگشت',
            ];
        }

        return $entries;
    }

    /** مانده‌ای که فروشگاه هنوز بابت این فاکتور/هزینه نپرداخته */
    protected static function documentRemaining(Model $doc): float
    {
        if (! Schema::hasColumn($doc->getTable(), 'payment_status')) {
            return 0.0;
        }
        if (! in_array($doc->payment_status, [DocumentPaymentService::STATUS_UNPAID, DocumentPaymentService::STATUS_PARTIAL], true)) {
            return 0.0;
        }

        $remaining = DocumentPaymentService::remainingCredit($doc);
        if ($remaining > 0.009) {
            return $remaining;
        }
        if (DocumentPaymentService::supportsSplits() && $doc->payments()->exists()) {
            return 0.0;
        }

        return round((float) $doc->amount, 2);
    }

    protected static function saleItems(Purchase $purchase): string
    {
        $returnedQty = [];
        if ($purchase->relationLoaded('itemReturns')) {
            foreach ($purchase->itemReturns as $row) {
                $lineId = (int) ($row->purchased_product_id ?? 0);
                if ($lineId > 0) {
                    $returnedQty[$lineId] = ($returnedQty[$lineId] ?? 0) + (float) $row->quantity;
                }
            }
        }

        $labels = [];
        foreach ($purchase->purchasedProducts as $item) {
            $name = trim((string) ($item->display_name ?? $item->item_name ?? ($item->product->name ?? '')));
            if ($name === '') {
                continue;
            }
            $qty = (float) ($item->quantity ?? 0) + (float) ($returnedQty[(int) $item->id] ?? 0);
            if ($qty <= 0) {
                $qty = (float) ($item->quantity ?? 1);
            }
            $labels[] = $qty > 1 ? $name.' × '.rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') : $name;
        }

        return implode('، ', $labels);
    }
}
