<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class SenfAkasiAccess
{
    public const GUILD_ROLE_ID = 2;

    public const SUPER_ADMIN_PHONE = '09399166196';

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
        return self::hasAdminRole($user) || self::isSenfSuperAdmin($user);
    }

    public static function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?: '';
        if (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0'.$digits;
        }

        return $digits;
    }

    public static function isSenfSuperAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $phone = self::normalizePhone($user->phone ?: ($user->username ?? null));

        return $phone === self::SUPER_ADMIN_PHONE;
    }

    public static function hasAdminRole(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->roles()->where('id', User::USER_TYPE_KEY['ادمین'])->exists();
    }

    public static function isSenfAdmin(?User $user): bool
    {
        if (self::isSenfSuperAdmin($user)) {
            return true;
        }
        if (! self::hasAdminRole($user)) {
            return false;
        }
        if (Schema::hasColumn('users', 'project_type')
            && ProjectType::normalize($user->project_type) === ProjectType::OIL) {
            return false;
        }
        if (Schema::hasColumn('users', 'project_type')
            && ProjectType::normalize($user->project_type) === ProjectType::SENF) {
            return true;
        }

        return ! empty($user->city_id) && empty($user->shop_staff_role);
    }

    public static function isSenfCityAdmin(?User $user): bool
    {
        return self::isSenfAdmin($user) && ! self::isSenfSuperAdmin($user);
    }

    public static function ensureSenfAdmin(?User $user): void
    {
        if (! $user) {
            abort(response()->json(['message' => 'لطفاً وارد شوید.'], 401));
        }
        if (! self::isSenfAdmin($user)) {
            abort(response()->json(['message' => 'این عملیات فقط برای ادمین صنف است.'], 403));
        }
        if (self::isSenfCityAdmin($user) && empty($user->city_id)) {
            abort(response()->json(['message' => 'برای این ادمین شهری تعیین نشده است.'], 403));
        }
    }

    public static function ensureSenfSuperAdmin(?User $user): void
    {
        if (! $user) {
            abort(response()->json(['message' => 'لطفاً وارد شوید.'], 401));
        }
        if (! self::isSenfSuperAdmin($user)) {
            abort(response()->json(['message' => 'این عملیات فقط برای سوپرادمین است.'], 403));
        }
    }

    /**
     * null یعنی بدون محدودیت شهری (سوپرادمین بدون فیلتر).
     */
    public static function scopedCityId(?User $user, ?Request $request = null): ?int
    {
        self::ensureSenfAdmin($user);

        if (self::isSenfSuperAdmin($user)) {
            if ($request && $request->filled('city_id')) {
                return (int) $request->input('city_id');
            }

            return null;
        }

        return (int) $user->city_id;
    }

    public static function resolveWriteCityId(Request $request, ?User $user): int
    {
        self::ensureSenfAdmin($user);

        if (self::isSenfCityAdmin($user)) {
            return (int) $user->city_id;
        }

        $cityId = (int) $request->input('city_id');
        if ($cityId <= 0) {
            abort(response()->json(['message' => 'شهر را انتخاب کنید.'], 422));
        }

        return $cityId;
    }

    public static function assertCityAccess(?User $user, $resourceCityId, string $message = 'شما مجوز دسترسی به این منبع را ندارید.'): void
    {
        self::ensureSenfAdmin($user);

        if (self::isSenfSuperAdmin($user)) {
            return;
        }

        if (empty($resourceCityId) || (int) $resourceCityId !== (int) $user->city_id) {
            abort(response()->json(['message' => $message], 403));
        }
    }

    public static function ceremonyCityId($ceremony): ?int
    {
        if (! $ceremony) {
            return null;
        }
        $ceremony->loadMissing(['talar', 'garden']);
        $talarCity = $ceremony->talar->city_id ?? null;
        $gardenCity = $ceremony->garden->city_id ?? null;

        if ($talarCity) {
            return (int) $talarCity;
        }
        if ($gardenCity) {
            return (int) $gardenCity;
        }

        return null;
    }

    public static function assertCeremonyCityAccess(?User $user, $ceremony): void
    {
        self::ensureSenfAdmin($user);
        if (self::isSenfSuperAdmin($user)) {
            return;
        }

        $ceremony->loadMissing(['talar', 'garden']);
        $cityId = (int) $user->city_id;
        $talarCity = $ceremony->talar->city_id ?? null;
        $gardenCity = $ceremony->garden->city_id ?? null;
        $matches = ((int) $talarCity === $cityId) || ((int) $gardenCity === $cityId);

        if (! $matches) {
            abort(response()->json(['message' => 'شما مجوز دسترسی به این مراسم را ندارید.'], 403));
        }
    }

    /**
     * @return string[]
     */
    public static function senfPhonesForCity(?int $cityId): array
    {
        $guild = self::senfGuildUserQuery();
        $photo = User::query()->whereHas('roles', function ($roleQuery) {
            $roleQuery->whereIn('id', self::PHOTO_ROLE_IDS);
        });

        if ($cityId) {
            $guild->where('city_id', $cityId);
            $photo->where('city_id', $cityId);
        }

        return $guild->pluck('phone')
            ->merge($photo->pluck('phone'))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public static function ensureSuperAdminRole(?User $user): void
    {
        if (! self::isSenfSuperAdmin($user) || self::hasAdminRole($user)) {
            return;
        }

        $user->roles()->syncWithoutDetaching([
            User::USER_TYPE_KEY['ادمین'] => ['status' => 'تایید شده'],
        ]);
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
        if (self::isPlatformAdmin($user) || self::isSenfSuperAdmin($user)) {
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

    public static function senfCityAdminQuery()
    {
        $query = User::query()
            ->whereNotNull('city_id')
            ->where('city_id', '>', 0)
            ->where('phone', '!=', self::SUPER_ADMIN_PHONE)
            ->whereHas('roles', function ($q) {
                $q->where('id', User::USER_TYPE_KEY['ادمین']);
            });

        if (Schema::hasColumn('users', 'project_type')) {
            $query->where(function ($q) {
                $q->whereNull('project_type')
                    ->orWhere('project_type', '!=', ProjectType::OIL);
            });
            $query->where(function ($q) {
                $q->where('project_type', ProjectType::SENF)
                    ->orWhere(function ($legacy) {
                        $legacy->where(function ($staff) {
                            $staff->whereNull('shop_staff_role')
                                ->orWhere('shop_staff_role', '');
                        });
                    });
            });
        } else {
            $query->where(function ($staff) {
                $staff->whereNull('shop_staff_role')
                    ->orWhere('shop_staff_role', '');
            });
        }

        return $query;
    }

    /**
     * @return int[]
     */
    public static function cityIdsWithSenfAdmin(): array
    {
        return self::senfCityAdminQuery()
            ->pluck('city_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public static function cityHasSenfAdmin(int $cityId): bool
    {
        if ($cityId <= 0) {
            return false;
        }

        return self::senfCityAdminQuery()->where('city_id', $cityId)->exists();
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
