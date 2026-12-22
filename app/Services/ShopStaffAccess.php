<?php

namespace App\Services;

use App\Models\ShopEmployee;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class ShopStaffAccess
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_STAFF = 'staff';

    public const ROLE_AUDITOR = 'auditor';

    public static function isAuditor(?User $user): bool
    {
        return $user !== null && ($user->shop_staff_role ?? null) === self::ROLE_AUDITOR;
    }

    public static function isPlatformAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if (! $user->roles()->where('id', User::USER_TYPE_KEY['ادمین'])->exists()
            && ! \App\Support\SenfAkasiAccess::isSenfSuperAdmin($user)) {
            return false;
        }
        if (\App\Support\SenfAkasiAccess::isSenfSuperAdmin($user)) {
            return true;
        }
        if (\App\Support\SenfAkasiAccess::isSenfCityAdmin($user)) {
            return false;
        }

        return true;
    }

    public static function isOwner(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (($user->shop_staff_role ?? null) === self::ROLE_STAFF) {
            return false;
        }
        if (self::isAuditor($user)) {
            return ShopAuditorAccess::activeLink($user) !== null;
        }
        if (self::isPlatformAdmin($user)) {
            return true;
        }
        $role = $user->shop_staff_role;
        if ($role === self::ROLE_OWNER) {
            return true;
        }
        if (! $user->atelier_id) {
            return false;
        }

        if (! Schema::hasTable('shop_employees') || ! Schema::hasColumn('shop_employees', 'user_id')) {
            return true;
        }

        return ! ShopEmployee::where('user_id', $user->id)->exists();
    }

    public static function isShopStaff(?User $user): bool
    {
        if (! $user || ! $user->atelier_id || self::isAuditor($user)) {
            return false;
        }

        return $user->shop_staff_role === self::ROLE_STAFF
            || ShopEmployee::query()->where('user_id', $user->id)->exists();
    }

    /**
     * @return array<int, string>
     */
    public static function permissionKeysFor(?User $user): array
    {
        if (! $user) {
            return [];
        }
        if (self::isOwner($user)) {
            return ShopPermissionCatalog::keys();
        }
        if (self::isAuditor($user)) {
            return [];
        }

        $employee = self::employeeFor($user);
        if (! $employee || ! $employee->is_active) {
            return [];
        }

        $raw = $employee->permissions;
        if (! is_array($raw)) {
            return [];
        }

        return ShopPermissionCatalog::sanitize($raw);
    }

    public static function can(?User $user, string $permission): bool
    {
        if (self::isOwner($user)) {
            return true;
        }

        return in_array($permission, self::permissionKeysFor($user), true);
    }

    public static function employeeFor(?User $user): ?ShopEmployee
    {
        if (! $user || ! Schema::hasTable('shop_employees') || ! Schema::hasColumn('shop_employees', 'user_id')) {
            return null;
        }

        return ShopEmployee::where('user_id', $user->id)->first();
    }

    /**
     * شماره موبایل سازنده/صاحب فروشگاه — نه کارمند و نه حسابدار.
     * برای پیامک‌های سیستمی (کمبود اعتبار، نتیجهٔ سفارش پکیج پیامک، …).
     */
    public static function resolveShopCreatorPhone(int $atelierId): ?string
    {
        if ($atelierId <= 0) {
            return null;
        }

        $base = User::query()
            ->where('atelier_id', $atelierId)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where(function ($q) {
                $q->whereNull('shop_staff_role')
                    ->orWhereNotIn('shop_staff_role', [self::ROLE_STAFF, self::ROLE_AUDITOR]);
            });

        if (Schema::hasTable('shop_employees') && Schema::hasColumn('shop_employees', 'user_id')) {
            $base->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('shop_employees')
                    ->whereColumn('shop_employees.user_id', 'users.id');
            });
        }

        $phone = (clone $base)
            ->where('shop_staff_role', self::ROLE_OWNER)
            ->orderBy('id')
            ->value('phone');
        if (is_string($phone) && trim($phone) !== '') {
            return trim($phone);
        }

        $phone = (clone $base)
            ->whereHas('roles', function ($q) {
                $q->where('id', User::USER_TYPE_KEY['فروشگاه']);
            })
            ->orderBy('id')
            ->value('phone');
        if (is_string($phone) && trim($phone) !== '') {
            return trim($phone);
        }

        // بدون fallback به کارمند/حسابدار: اگر صاحب پیدا نشد، پیامک نرود
        return null;
    }

    public static function assertStaffMayLogin(User $user): ?string
    {
        if (! self::isShopStaff($user) || self::isOwner($user)) {
            return null;
        }
        $employee = self::employeeFor($user);
        if (! $employee) {
            return 'حساب کارمندی شما یافت نشد.';
        }
        if (! $employee->is_active) {
            return 'حساب شما غیرفعال است. با صاحب فروشگاه تماس بگیرید.';
        }

        return null;
    }

    /**
     * فیلدهای نشست برای پاسخ لاگین /user.
     *
     * @return array<string, mixed>
     */
    public static function sessionFields(User $user): array
    {
        $keys = self::permissionKeysFor($user);
        $owner = self::isOwner($user);
        $auditor = self::isAuditor($user);
        $employee = $auditor ? null : self::employeeFor($user);

        $fields = [
            'shop_is_owner' => $owner,
            'shop_permissions' => $keys,
            'shop_employee_id' => $employee ? (int) $employee->id : null,
            'shop_features' => ShopFeatureFlags::forAtelier($user->atelier_id ? (int) $user->atelier_id : null),
            'shop_is_auditor' => $auditor,
            'shop_contract_required' => ShopContractService::isRequiredFor($user),
        ];
        if ($auditor) {
            $fields['auditor_shops'] = ShopAuditorAccess::shopsFor($user);
            $fields['requires_shop_selection'] = ! $owner;
        }

        return $fields;
    }

    /**
     * پاسخ کامل نشست (مثل پاسخ لاگین، بدون توکن).
     *
     * @return array<string, mixed>
     */
    public static function sessionPayload(User $user): array
    {
        $user->load(['roles', 'atelier']);
        $shopFields = self::sessionFields($user);
        $userArr = $user->toArray();
        if (isset($userArr['atelier']) && is_array($userArr['atelier'])) {
            $userArr['atelier']['shop_features'] = $shopFields['shop_features'];
        }
        $payload = array_merge(['user' => array_merge($userArr, $shopFields)], $shopFields);
        if ($user->atelier) {
            $payload['shop_access'] = $user->atelier->accessStatusForApi();
        }

        return $payload;
    }
}
