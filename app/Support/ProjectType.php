<?php

namespace App\Support;

class ProjectType
{
    public const SHOP = 'shop';

    public const OIL = 'oil';

    public const SENF = 'senf';

    public static function normalize(?string $value): string
    {
        if ($value === self::OIL) {
            return self::OIL;
        }
        if ($value === self::SENF) {
            return self::SENF;
        }

        return self::SHOP;
    }

    public static function label(string $value): string
    {
        $normalized = self::normalize($value);
        if ($normalized === self::OIL) {
            return 'تعویض روغن';
        }
        if ($normalized === self::SENF) {
            return 'صنف عکاسی';
        }

        return 'فروشگاه';
    }
}
