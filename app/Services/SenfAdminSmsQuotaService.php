<?php

namespace App\Services;

use App\Exceptions\InsufficientSenfAdminSmsQuotaException;
use App\Models\User;
use App\Support\SenfAkasiAccess;
use App\Support\SenfSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SenfAdminSmsQuotaService
{
    public const FREE_SMS_ON_LOGIN = 20;

    public const LOW_QUOTA_THRESHOLD = 5;

    public const TABLE = 'senf_admin_sms_quotas';

    public static function appliesTo(?User $user): bool
    {
        return SenfAkasiAccess::isSenfCityAdmin($user);
    }

    public static function countSmsParts(string $message): int
    {
        return ShopSmsQuotaService::countSmsParts($message);
    }

    public static function ensureGift(?User $user): void
    {
        if (! self::appliesTo($user)) {
            return;
        }

        SenfSchema::ensure();
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        DB::transaction(function () use ($user) {
            $row = DB::table(self::TABLE)->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $row) {
                DB::table(self::TABLE)->insert([
                    'user_id' => $user->id,
                    'balance' => self::FREE_SMS_ON_LOGIN,
                    'gifted' => 1,
                    'low_notified' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return;
            }

            if (! (int) $row->gifted) {
                DB::table(self::TABLE)->where('user_id', $user->id)->update([
                    'balance' => max(0, (int) $row->balance) + self::FREE_SMS_ON_LOGIN,
                    'gifted' => 1,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public static function getBalance(User $user): int
    {
        self::ensureGift($user);
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }

        return max(0, (int) DB::table(self::TABLE)->where('user_id', $user->id)->value('balance'));
    }

    public static function summary(?User $user): array
    {
        if (! self::appliesTo($user)) {
            return [
                'applies' => false,
                'balance' => null,
                'chars_per_sms' => ShopSmsQuotaService::CHARS_PER_SMS_PART,
                'low_quota' => false,
                'low_quota_threshold' => self::LOW_QUOTA_THRESHOLD,
                'free_sms' => self::FREE_SMS_ON_LOGIN,
                'message' => null,
            ];
        }

        $balance = self::getBalance($user);

        return [
            'applies' => true,
            'balance' => $balance,
            'chars_per_sms' => ShopSmsQuotaService::CHARS_PER_SMS_PART,
            'low_quota' => $balance <= self::LOW_QUOTA_THRESHOLD,
            'low_quota_threshold' => self::LOW_QUOTA_THRESHOLD,
            'free_sms' => self::FREE_SMS_ON_LOGIN,
            'message' => $balance <= self::LOW_QUOTA_THRESHOLD
                ? 'شارژ پیامکی رو به اتمام است.'
                : null,
        ];
    }

    public static function deductForMessage(User $user, string $message): int
    {
        if (! self::appliesTo($user)) {
            return 0;
        }

        $parts = self::countSmsParts($message);
        if ($parts === 0) {
            return 0;
        }

        self::ensureGift($user);

        DB::transaction(function () use ($user, $parts) {
            $row = DB::table(self::TABLE)->where('user_id', $user->id)->lockForUpdate()->first();
            $balance = $row ? max(0, (int) $row->balance) : 0;
            if ($balance < $parts) {
                throw new InsufficientSenfAdminSmsQuotaException($parts, $balance);
            }

            DB::table(self::TABLE)->where('user_id', $user->id)->update([
                'balance' => $balance - $parts,
                'updated_at' => now(),
            ]);
        });

        $newBalance = self::getBalance($user);
        if ($newBalance > self::LOW_QUOTA_THRESHOLD) {
            DB::table(self::TABLE)->where('user_id', $user->id)->update([
                'low_notified' => 0,
                'updated_at' => now(),
            ]);
        } elseif (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('user_id', $user->id)->update([
                'low_notified' => 1,
                'updated_at' => now(),
            ]);
        }

        return $parts;
    }

    public static function charge(User $user, int $amount): int
    {
        self::ensureGift($user);
        if ($amount < 1 || ! Schema::hasTable(self::TABLE)) {
            return self::getBalance($user);
        }

        DB::transaction(function () use ($user, $amount) {
            $row = DB::table(self::TABLE)->where('user_id', $user->id)->lockForUpdate()->first();
            $balance = $row ? max(0, (int) $row->balance) : 0;
            DB::table(self::TABLE)->where('user_id', $user->id)->update([
                'balance' => $balance + $amount,
                'low_notified' => ($balance + $amount) > self::LOW_QUOTA_THRESHOLD ? 0 : 1,
                'updated_at' => now(),
            ]);
        });

        return self::getBalance($user);
    }
}
