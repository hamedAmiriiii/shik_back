<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\ShopPartnerCapitalMovement;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AccountingPartnerCapitalPoster
{
    public static function post(ShopPartnerCapitalMovement $movement): ?AccountingVoucher
    {
        $atelierId = (int) $movement->atelier_id;
        $amount = round((float) $movement->amount, 2);
        $shopAccountId = (int) ($movement->shop_account_id ?? 0);
        if ($atelierId <= 0 || $amount < 0.01 || $shopAccountId <= 0 || ! AccountingLedger::ready()) {
            return null;
        }

        $incoming = $movement->isIncoming();
        $partnerName = trim((string) $movement->partner_name) ?: 'شریک';
        $cashAccountId = AccountingLedger::shopCashAccountId($atelierId, $shopAccountId);
        $equityAccountId = AccountingLedger::mapped($atelierId, 'partner_capital.equity');

        try {
            $lines = [];
            if ($incoming) {
                AccountingLedger::push(
                    $lines,
                    $cashAccountId,
                    $amount,
                    0,
                    'ورود پول سرمایه '.$partnerName
                );
                AccountingLedger::push(
                    $lines,
                    $equityAccountId,
                    0,
                    $amount,
                    'افزایش سرمایه '.$partnerName
                );
            } else {
                AccountingLedger::push(
                    $lines,
                    $equityAccountId,
                    $amount,
                    0,
                    'کاهش سرمایه '.$partnerName
                );
                AccountingLedger::push(
                    $lines,
                    $cashAccountId,
                    0,
                    $amount,
                    'برداشت سرمایه '.$partnerName
                );
            }

            $title = $incoming ? 'افزایش سرمایه شریک' : 'کاهش سرمایه شریک';

            return AccountingVoucherService::post(
                $atelierId,
                $movement->occurred_on,
                $title.' — '.$partnerName.' #'.$movement->id,
                AccountingVoucher::SOURCE_PARTNER_CAPITAL,
                (int) $movement->id,
                $lines
            );
        } catch (RuntimeException $e) {
            Log::error('سند سرمایه شریک ثبت نشد', [
                'movement_id' => $movement->id,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
