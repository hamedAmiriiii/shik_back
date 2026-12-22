<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class SenfAkasiAccess
{
    public const GUILD_ROLE_ID = 2;

    /** @var int[] */
    public const PHOTO_ROLE_IDS = [3, 4, 5];

    public static function requested(Request $request): bool
    {
        $value = strtolower(trim((string) $request->input('project_type', '')));

        return $value === ProjectType::SENF || $request->boolean('senf');
    }

    /**
     * ثبت‌نام فروشگاه همیشه کد پیامکی دارد. ثبت واحد صنفی / عکاس این کد را ندارد.
     *
     * @param  int[]  $types
     */
    public static function isShopRegistration(Request $request, array $types): bool
    {
        if (! in_array(User::USER_TYPE_KEY['فروشگاه'], $types, true)) {
            return false;
        }
        if (self::requested($request)) {
            return false;
        }

        return $request->filled('verification_code');
    }

    /**
     * @param  int[]  $types
     */
    public static function isSenfRegistration(Request $request, array $types): bool
    {
        if (self::isShopRegistration($request, $types)) {
            return false;
        }
        if (self::requested($request)) {
            return true;
        }
        if (count(array_intersect($types, self::PHOTO_ROLE_IDS)) > 0) {
            return true;
        }

        return in_array(self::GUILD_ROLE_ID, $types, true) && ! $request->filled('verification_code');
    }

    public static function isPlatformAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->roles()->where('id', User::USER_TYPE_KEY['ادمین'])->exists();
    }

    public static function isOilAccount(?User $user): bool
    {
        if (! $user || ! Schema::hasColumn('users', 'project_type')) {
            return false;
        }

        return ProjectType::normalize($user->project_type) === ProjectType::OIL;
    }

    public static function looksLikeLegacyGuild(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (! empty($user->shop_staff_role)) {
            return false;
        }
        if (! $user->roles()->where('id', self::GUILD_ROLE_ID)->exists()) {
            return false;
        }

        return ! empty($user->city_id);
    }

    public static function isSenfAccount(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (self::isPlatformAdmin($user)) {
            return true;
        }
        if (Schema::hasColumn('users', 'project_type')
            && ProjectType::normalize($user->project_type) === ProjectType::SENF) {
            return true;
        }
        if ($user->roles()->whereIn('id', self::PHOTO_ROLE_IDS)->exists()) {
            return true;
        }

        return self::looksLikeLegacyGuild($user);
    }

    public static function isShopAccount(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (self::isPlatformAdmin($user)) {
            return true;
        }
        if (self::isOilAccount($user)) {
            return false;
        }
        if (Schema::hasColumn('users', 'project_type')
            && ProjectType::normalize($user->project_type) === ProjectType::SENF) {
            return false;
        }
        if (in_array((string) ($user->shop_staff_role ?? ''), ['owner', 'staff', 'auditor'], true)) {
            return true;
        }
        if ($user->roles()->where('id', self::GUILD_ROLE_ID)->exists()
            && ! self::looksLikeLegacyGuild($user)
            && ! $user->roles()->whereIn('id', self::PHOTO_ROLE_IDS)->exists()) {
            return true;
        }

        return false;
    }

    public static function senfGuildUserQuery()
    {
        $query = User::query()->whereHas('roles', function ($q) {
            $q->where('id', self::GUILD_ROLE_ID);
        });

        $query->where(function ($q) {
            if (Schema::hasColumn('users', 'project_type')) {
                $q->where('project_type', ProjectType::SENF)
                    ->orWhere(function ($legacy) {
                        $legacy->where(function ($type) {
                            $type->whereNull('project_type')
                                ->orWhere('project_type', ProjectType::SHOP)
                                ->orWhere('project_type', '');
                        })
                            ->whereNull('shop_staff_role')
                            ->whereNotNull('city_id');
                    });
            } else {
                $q->whereNull('shop_staff_role')->whereNotNull('city_id');
            }
        });

        return $query;
    }
}
