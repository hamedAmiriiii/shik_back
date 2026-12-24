<?php

namespace App\Services;

use App\Models\Setting;

class SaleDiscountService
{
    public const SETTING_KEY = 'max_sale_discount_percent';

    public const DEFAULT_PERCENT = 15.0;

    public static function normalizeDigits($value): string
    {
        return strtr(trim((string) $value), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.',
        ]);
    }

    public static function normalizePercent($value): float
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_PERCENT;
        }

        $normalized = self::normalizeDigits($value);
        $percent = (float) $normalized;
        if (! is_finite($percent)) {
            return self::DEFAULT_PERCENT;
        }

        return round(max(0, min(100, $percent)), 2);
    }

    /**
     * @return string|null مقدار ذخیره‌شدنی، یا null اگر نامعتبر باشد
     */
    public static function validatedSettingValue($value): ?string
    {
        $raw = self::normalizeDigits($value);
        if ($raw === '' || ! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100) {
            return null;
        }

        return (string) self::normalizePercent($raw);
    }

    public static function maxPercent(?int $atelierId = null): float
    {
        if ($atelierId !== null && $atelierId > 0) {
            Setting::setShopContext($atelierId);
        }

        return self::normalizePercent(Setting::get(self::SETTING_KEY, self::DEFAULT_PERCENT));
    }

    public static function maxAmount(float $grossTotal, ?int $atelierId = null): float
    {
        $grossTotal = max(0, $grossTotal);
        $percent = self::maxPercent($atelierId);

        return (float) floor($grossTotal * $percent / 100);
    }

    /**
     * @return string|null پیام خطا اگر تخفیف از سقف فروشگاه بیشتر باشد
     */
    public static function limitError(float $discountAmount, float $grossTotal, ?int $atelierId = null): ?string
    {
        $discountAmount = max(0, $discountAmount);
        if ($discountAmount < 0.01) {
            return null;
        }

        $grossTotal = max(0, $grossTotal);
        $percent = self::maxPercent($atelierId);
        $maxAmount = self::maxAmount($grossTotal, $atelierId);
        if ($discountAmount <= $maxAmount + 0.01) {
            return null;
        }

        $percentLabel = rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');

        return 'مبلغ تخفیف نمی‌تواند بیشتر از '.number_format($maxAmount, 0).' تومان ('.$percentLabel.'٪ مبلغ کل) باشد.';
    }
}
