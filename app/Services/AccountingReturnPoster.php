<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\Purchase;
use App\Models\PurchaseItemReturn;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AccountingReturnPoster
{
    /**
     * @param  array{
     *   loyalty?: float,
     *   cash?: float,
     *   card?: float,
     *   card_credit?: float,
     *   card_account?: float,
     *   wallet?: float,
     *   ar?: float,
     *   cheque?: float,
     *   pos?: float,
     *   shop_account_id?: int|null
     * }  $settlement
     */
    public static function post(PurchaseItemReturn $log, array $settlement = []): ?AccountingVoucher
    {
        $atelierId = (int) $log->atelier_id;
        $sale = round((float) $log->return_sale_total, 2);
        $cost = round((float) $log->return_purchase_total, 2);
        if ($atelierId <= 0 || (int) $log->id <= 0 || ! AccountingLedger::ready()) {
            return null;
        }
        if ($sale < 0.01 && $cost < 0.01) {
            return null;
        }

        $purchasePosted = AccountingVoucherService::findPosted(
            $atelierId,
            AccountingVoucher::SOURCE_PURCHASE,
            (int) $log->purchase_id
        );
        if (! $purchasePosted) {
            return null;
        }

        $invEventKey = 'purchase_return.inv_catalog';
        if ($log->produced_good_id) {
            $invEventKey = 'purchase_return.inv_finished';
        } elseif ($log->raw_material_id) {
            $invEventKey = 'purchase_return.inv_raw';
        }

        $loyalty = round((float) ($settlement['loyalty'] ?? 0), 2);
        $cash = round((float) ($settlement['cash'] ?? 0), 2);
        $cardCredit = round((float) ($settlement['card_credit'] ?? 0), 2);
        $bankRefund = round((float) ($settlement['cheque_bank_refunded'] ?? 0), 2);
        $chequeCredit = round((float) ($settlement['cheque_credit'] ?? 0), 2);
        $cardAccount = round((float) ($settlement['card_account'] ?? 0), 2);
        $ar = round((float) ($settlement['ar'] ?? 0), 2);
        $cheque = round((float) ($settlement['cheque'] ?? 0), 2);
        $pos = round((float) ($settlement['pos'] ?? 0), 2);
        $shopAccountId = (int) ($settlement['shop_account_id'] ?? 0);

        // سازگاری با settlement قدیمی که فقط wallet داشت
        if ($cash < 0.01 && $cardCredit < 0.01 && $cardAccount < 0.01 && $pos < 0.01) {
            $wallet = round((float) ($settlement['wallet'] ?? 0), 2);
            if ($wallet >= 0.01) {
                $cardCredit = $wallet;
            }
        }

        $credits = round($loyalty + $cash + $bankRefund + $chequeCredit + $cardCredit + $cardAccount + $ar + $cheque + $pos, 2);
        if ($sale >= 0.01 && $credits < 0.01) {
            $cash = $sale;
            $credits = $sale;
        }

        try {
            $returnGross = $credits > 0 ? $credits : $sale;
            // فقط اگر سند فروش اصلی آرتیکل VAT خروجی داشته باشد، برگشت هم جدا شود
            // (فروش‌های قبل از روشن‌شدن sale_vat_enabled دست‌نخورده بمانند).
            $originalHadVat = self::purchaseVoucherHasVatOutput($purchasePosted, $atelierId);
            $vatSplit = $originalHadVat
                ? SaleVatService::splitGross($atelierId, $returnGross)
                : ['net' => $returnGross, 'vat' => 0.0];
            $returnNet = round((float) $vatSplit['net'], 2);
            $returnVat = round((float) $vatSplit['vat'], 2);

            $lines = [];
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.discount'),
                $returnNet,
                0,
                'برگشت از فروش'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.vat_output'),
                $returnVat,
                0,
                'برگشت ارزش افزوده فروش'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.loyalty'),
                0,
                $loyalty,
                'برگشت اعتبار مصرف‌شده'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.cash'),
                0,
                $cash,
                'برگشت نقد از صندوق'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.pos'),
                0,
                $pos,
                'برگشت کارت از کارتخوان'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.ar'),
                0,
                round($cardCredit + $chequeCredit + $ar, 2),
                $ar >= 0.01 ? 'بستن طلب / اعتبار مشتری' : 'برگشت به اعتبار مشتری'
            );
            if ($bankRefund >= 0.01) {
                AccountingLedger::push(
                    $lines,
                    AccountingLedger::accountId($atelierId, ChartOfAccountsSeeder::CODE_REFUND_CLEARING),
                    0,
                    $bankRefund,
                    'پرداخت سهم چک وصول‌شده به مشتری بدون تعیین حساب مبدأ'
                );
            }
            if ($cardAccount >= 0.01) {
                $accountId = $shopAccountId > 0
                    ? AccountingLedger::shopCashAccountId($atelierId, $shopAccountId)
                    : AccountingLedger::mapped($atelierId, 'purchase_return.cash');
                AccountingLedger::push(
                    $lines,
                    $accountId,
                    0,
                    $cardAccount,
                    'برگشت کارت از حساب فروشگاه'
                );
            }
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.cheque_receivable'),
                0,
                $cheque,
                'کاهش چک دریافتنی'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, $invEventKey),
                $cost,
                0,
                'بازگشت موجودی'
            );
            AccountingLedger::push(
                $lines,
                AccountingLedger::mapped($atelierId, 'purchase_return.cogs'),
                0,
                $cost,
                'برگشت بها'
            );

            if (count($lines) < 2) {
                return null;
            }

            return AccountingVoucherService::post(
                $atelierId,
                AccountingLedger::eventDate($log->getRawOriginal('created_at')),
                'برگشت فروش #'.$log->purchase_id,
                AccountingVoucher::SOURCE_PURCHASE_RETURN,
                (int) $log->id,
                $lines
            );
        } catch (RuntimeException $e) {
            Log::error('سند برگشت ثبت نشد', [
                'return_id' => $log->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public static function reverseForPurchase(Purchase $purchase): void
    {
        $atelierId = (int) $purchase->atelier_id;
        if ($atelierId <= 0 || ! AccountingLedger::ready() || ! Schema::hasTable('purchase_item_returns')) {
            return;
        }

        $ids = PurchaseItemReturn::query()
            ->where('purchase_id', $purchase->id)
            ->pluck('id');
        foreach ($ids as $id) {
            AccountingVoucherService::reversePostedIfAny(
                $atelierId,
                AccountingVoucher::SOURCE_PURCHASE_RETURN,
                (int) $id
            );
        }
    }

    protected static function purchaseVoucherHasVatOutput(AccountingVoucher $voucher, int $atelierId): bool
    {
        try {
            $vatAccountId = AccountingLedger::mapped($atelierId, 'purchase.vat_output');
        } catch (RuntimeException $e) {
            return false;
        }

        $voucher->loadMissing('lines');
        foreach ($voucher->lines as $line) {
            if ((int) $line->account_id === $vatAccountId && round((float) $line->credit, 2) >= 0.01) {
                return true;
            }
        }

        return false;
    }
}
