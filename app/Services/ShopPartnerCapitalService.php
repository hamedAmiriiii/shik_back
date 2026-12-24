<?php

namespace App\Services;

use App\Models\ShopAccount;
use App\Models\ShopPartner;
use App\Models\ShopPartnerCapitalMovement;
use App\Tools\PriceTools;
use Carbon\Carbon;
use InvalidArgumentException;

class ShopPartnerCapitalService
{
    public static function cashRequiredMessage(): string
    {
        return 'جدول گردش سرمایه شرکا آماده نیست. فایل create_shop_partner_capital_movements_manual.sql را اجرا کنید.';
    }

    /**
     * اختلاف سرمایه را به‌صورت ورود یا خروج پول ثبت می‌کند.
     * نوع دارایی بعداً با خرید مشخص می‌شود؛ اینجا فقط پول جابه‌جا می‌شود.
     *
     * @param  array{shop_account_id?: int|null, user_name?: string|null, notes?: string|null}  $input
     */
    public static function recordCashChange(
        int $atelierId,
        ShopPartner $partner,
        float $capitalBefore,
        float $capitalAfter,
        array $input
    ): ?ShopPartnerCapitalMovement {
        $before = PriceTools::roundToman($capitalBefore);
        $after = PriceTools::roundToman($capitalAfter);
        $delta = PriceTools::roundToman($after - $before);
        if (abs($delta) < 0.01) {
            return null;
        }

        if (! ShopPartnerCapitalMovement::tableReady()) {
            throw new InvalidArgumentException(self::cashRequiredMessage());
        }

        $account = self::requireAccount($atelierId, (int) ($input['shop_account_id'] ?? 0));
        $incoming = $delta > 0;
        $amount = abs($delta);

        if (! $incoming) {
            $available = ShopAccountBalanceService::availableBalance($account);
            if ($available + 0.001 < $amount) {
                throw new InvalidArgumentException(
                    'موجودی حساب کافی نیست. موجودی: '.number_format($available, 0).' تومان'
                );
            }
        }

        $movement = ShopPartnerCapitalMovement::create([
            'atelier_id' => $atelierId,
            'partner_id' => (int) $partner->id,
            'partner_name' => (string) $partner->name,
            'shop_account_id' => (int) $account->id,
            'direction' => $incoming
                ? ShopPartnerCapitalMovement::DIRECTION_IN
                : ShopPartnerCapitalMovement::DIRECTION_OUT,
            'amount' => $amount,
            'capital_before' => $before,
            'capital_after' => $after,
            'occurred_on' => Carbon::now('Asia/Tehran')->toDateString(),
            'user_name' => $input['user_name'] ?? null,
            'notes' => $input['notes'] ?? null,
        ]);

        AccountingPartnerCapitalPoster::post($movement->fresh(['shopAccount']));

        return $movement->fresh(['shopAccount']);
    }

    public static function netPostedCapital(int $atelierId, int $partnerId): float
    {
        if ($partnerId <= 0 || ! ShopPartnerCapitalMovement::tableReady()) {
            return 0.0;
        }

        $rows = ShopPartnerCapitalMovement::query()
            ->where('atelier_id', $atelierId)
            ->where('partner_id', $partnerId)
            ->get(['direction', 'amount']);

        $net = 0.0;
        foreach ($rows as $row) {
            $amount = PriceTools::roundToman((float) $row->amount);
            $net = PriceTools::roundToman(
                $row->direction === ShopPartnerCapitalMovement::DIRECTION_IN
                    ? $net + $amount
                    : $net - $amount
            );
        }

        return $net;
    }

    protected static function requireAccount(int $atelierId, int $shopAccountId): ShopAccount
    {
        if ($shopAccountId <= 0) {
            throw new InvalidArgumentException('حساب واریز یا برداشت سرمایه را انتخاب کنید.');
        }

        $account = ShopAccount::query()->find($shopAccountId);
        if (! $account || (int) $account->atelier_id !== $atelierId || ! $account->is_active) {
            throw new InvalidArgumentException('حساب انتخاب‌شده معتبر نیست.');
        }

        return $account;
    }
}
