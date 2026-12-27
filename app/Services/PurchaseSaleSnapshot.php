<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchaseItemReturn;
use Illuminate\Support\Facades\Schema;

/**
 * مبلغ اصلی فاکتور در برابر ماندهٔ عملیاتی بعد از برگشت.
 * فاکتورهای قدیمی که بعد از برگشت بازنویسی شده‌اند از روی لاگ برگشت بازسازی می‌شوند.
 */
class PurchaseSaleSnapshot
{
    /**
     * @return array{
     *   rewritten: bool,
     *   remaining_sales: float,
     *   returned_sales: float,
     *   original_sales: float,
     *   remaining_cost: float,
     *   returned_cost: float,
     *   original_cost: float,
     *   original_cash: float,
     *   original_card: float,
     *   refunded_cash: float,
     *   refunded_card: float,
     *   remaining_cash: float,
     *   remaining_card: float,
     *   original_credit_used: float,
     *   remaining_credit_used: float,
     *   original_credit_earned: float,
     *   remaining_credit_earned: float
     * }
     */
    public static function forPurchase(Purchase $purchase): array
    {
        $purchase->loadMissing(['purchasedProducts']);
        $returns = self::returnsOf($purchase);

        $remainingSales = round($purchase->remainingLineSalesTotal(), 2);
        $remainingCost = round($purchase->remainingLinePurchaseCost(), 2);
        $returnedSales = round((float) $returns->sum(fn (PurchaseItemReturn $row) => (float) $row->return_sale_total), 2);
        $returnedCost = round((float) $returns->sum(fn (PurchaseItemReturn $row) => (float) $row->return_purchase_total), 2);
        $refundedCash = round((float) $returns->sum(fn (PurchaseItemReturn $row) => (float) ($row->cash_refunded ?? 0)), 2);
        $refundedCard = round((float) $returns->sum(fn (PurchaseItemReturn $row) => (float) ($row->card_refunded ?? 0)), 2);
        $earnedReversed = round((float) $returns->sum(fn (PurchaseItemReturn $row) => (float) ($row->credit_earned_reversed ?? 0)), 2);

        $storedSales = round((float) $purchase->total_amount, 2);
        $rewritten = self::amountsRewritten($storedSales, $remainingSales, $returnedSales);

        $originalSales = $rewritten
            ? round($remainingSales + $returnedSales, 2)
            : ($storedSales > 0.009 ? $storedSales : round($remainingSales + $returnedSales, 2));
        if ($originalSales <= 0.009) {
            $originalSales = round($remainingSales + $returnedSales, 2);
        }

        $originalCost = round($remainingCost + $returnedCost, 2);

        $storedCash = round((float) $purchase->cash_amount, 2);
        $storedCard = round((float) $purchase->card_amount, 2);
        $originalCash = $storedCash;
        $originalCard = $storedCard;
        if ($rewritten) {
            $originalCash = round($storedCash + $refundedCash, 2);
            $originalCard = round($storedCard + $refundedCard, 2);
            if ($returnedSales >= 0.01 && $refundedCash + $refundedCard < 0.01) {
                if ($remainingSales > 0.02 && $originalSales > $remainingSales + 0.02) {
                    $scale = $originalSales / $remainingSales;
                    $originalCash = round($storedCash * $scale, 2);
                    $originalCard = round($storedCard * $scale, 2);
                } elseif ($remainingSales <= 0.02 && $originalCash + $originalCard < 0.01) {
                    $payable = max(0, round(
                        $originalSales - (float) $purchase->discount_amount - (float) $purchase->credit_used,
                        2
                    ));
                    $originalCash = $payable;
                    $originalCard = 0.0;
                }
            }
        }

        $remainingCash = max(0, round($originalCash - $refundedCash, 2));
        $remainingCard = max(0, round($originalCard - $refundedCard, 2));

        // اعتبار مصرفی/کسب‌شده هنوز با مانده عملیاتی همگام می‌شود.
        $remainingUsed = round((float) $purchase->credit_used, 2);
        $remainingEarned = round((float) $purchase->credit_earned, 2);
        $originalEarned = round($remainingEarned + $earnedReversed, 2);
        $originalUsed = $remainingUsed;
        if ($returnedSales >= 0.01 && $remainingSales > 0.02 && $originalSales > $remainingSales + 0.02) {
            $originalUsed = round($remainingUsed * ($originalSales / $remainingSales), 2);
        }

        return [
            'rewritten' => $rewritten,
            'remaining_sales' => $remainingSales,
            'returned_sales' => $returnedSales,
            'original_sales' => round($originalSales, 2),
            'remaining_cost' => $remainingCost,
            'returned_cost' => $returnedCost,
            'original_cost' => $originalCost,
            'original_cash' => round($originalCash, 2),
            'original_card' => round($originalCard, 2),
            'refunded_cash' => $refundedCash,
            'refunded_card' => $refundedCard,
            'remaining_cash' => $remainingCash,
            'remaining_card' => $remainingCard,
            'original_credit_used' => round($originalUsed, 2),
            'remaining_credit_used' => round($remainingUsed, 2),
            'original_credit_earned' => round($originalEarned, 2),
            'remaining_credit_earned' => round($remainingEarned, 2),
        ];
    }

    public static function originalSales(Purchase $purchase): float
    {
        return (float) self::forPurchase($purchase)['original_sales'];
    }

    public static function remainingSales(Purchase $purchase): float
    {
        return (float) self::forPurchase($purchase)['remaining_sales'];
    }

    /** فروش خالص مشتری: مبلغ اصلی منهای برگشت‌ها. */
    public static function netSales(Purchase $purchase): float
    {
        $snap = self::forPurchase($purchase);

        return max(0.0, round((float) $snap['original_sales'] - (float) $snap['returned_sales'], 2));
    }

    public static function isFullyReturned(Purchase $purchase): bool
    {
        $snap = self::forPurchase($purchase);

        return $snap['returned_sales'] >= 0.01 && $snap['remaining_sales'] <= 0.02;
    }

    public static function amountsRewritten(float $storedSales, float $remainingSales, float $returnedSales): bool
    {
        if ($returnedSales < 0.01) {
            return false;
        }
        if ($remainingSales <= 0.02 && $storedSales <= 0.02) {
            return true;
        }

        return abs($storedSales - $remainingSales) <= 0.05;
    }

    /**
     * @return \Illuminate\Support\Collection<int, PurchaseItemReturn>
     */
    protected static function returnsOf(Purchase $purchase)
    {
        if (! Schema::hasTable('purchase_item_returns')) {
            return collect();
        }
        if (! $purchase->relationLoaded('itemReturns')) {
            $purchase->load('itemReturns');
        }

        return $purchase->itemReturns ?? collect();
    }
}
