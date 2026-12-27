<?php

namespace App\Services;

use App\Models\Purchase;
use Illuminate\Support\Facades\Schema;

class CustomerPurchaseTotals
{
    /**
     * جمع فروش خالص هر شماره (فروش اصلی منهای برگشت).
     *
     * @param  array<int, string>  $phones
     * @return array<string, float>
     */
    public static function netSpentByPhones(int $atelierId, array $phones): array
    {
        $phones = array_values(array_unique(array_filter(array_map(
            static fn ($phone) => trim((string) $phone),
            $phones
        ))));
        $out = [];
        foreach ($phones as $phone) {
            $out[$phone] = 0.0;
        }
        if ($atelierId <= 0 || $phones === []) {
            return $out;
        }

        $with = ['purchasedProducts'];
        if (Schema::hasTable('purchase_item_returns')) {
            $with[] = 'itemReturns';
        }

        $purchases = Purchase::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('phone', $phones)
            ->with($with)
            ->get();

        foreach ($purchases as $purchase) {
            $phone = (string) $purchase->phone;
            $out[$phone] = round(($out[$phone] ?? 0) + PurchaseSaleSnapshot::netSales($purchase), 2);
        }

        return $out;
    }
}
