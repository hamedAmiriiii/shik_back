<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\ShopAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class DailyBalanceCheck
{
    const TABLE = 'daily_shop_balance_checks';

    public static function latestInMonth(int $atelierId, string $from, string $to): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return [];
        }

        return DB::table(self::TABLE)->where('atelier_id', $atelierId)
            ->whereBetween('date', [$from, $to])->orderBy('id')
            ->pluck('difference_count', 'date')->all();
    }

    private static function editable(int $atelierId, string $date): bool
    {
        return Schema::hasTable(self::TABLE) && DailyShopReconciliationService::isDateEditable($date)
            && ! AccountingPeriodCloseService::closeDateCovering($atelierId, $date);
    }

    // Only posted movements through the selected day. A reversal takes effect on its own date.
    private static function balances(int $atelierId, string $date): array
    {
        if (! AccountingLedger::ready()) {
            throw new InvalidArgumentException('دفتر حسابداری در دسترس نیست.');
        }

        $till = AccountingLedger::accountId($atelierId, ChartOfAccountsSeeder::CODE_TILL);
        $pos = AccountingLedger::mapped($atelierId, 'recon_deposit.pos');
        if ($till === $pos) {
            throw new InvalidArgumentException('اتصال صندوق و کارتخوان به یک حساب دفتر مجاز نیست.');
        }
        $ids = [$till => 'صندوق نقد', $pos => 'کارتخوان در راه'];
        foreach (ShopAccount::query()->forAtelier($atelierId)->active()->shopType()->get() as $shop) {
            if ($shop->isTill() || $shop->isPettyCash()) {
                continue;
            }
            $id = AccountingLedger::shopCashAccountId($atelierId, (int) $shop->id);
            if (isset($ids[$id])) {
                throw new InvalidArgumentException('اتصال حساب‌های فروشگاه به دفتر تکراری است.');
            }
            $ids[$id] = $shop->name;
        }

        $codes = AccountingAccount::query()->forAtelier($atelierId)->whereIn('id', array_keys($ids))
            ->pluck('code', 'id');
        $totals = DB::table('accounting_lines as l')
            ->join('accounting_vouchers as v', 'v.id', '=', 'l.voucher_id')
            ->where('v.atelier_id', $atelierId)->whereIn('v.status', ['posted', 'reversed'])
            ->whereDate('v.date', '<=', $date)->whereIn('l.account_id', array_keys($ids))
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, SUM(l.debit - l.credit) AS balance')
            ->pluck('balance', 'account_id');
        $rows = [];
        foreach ($ids as $id => $name) {
            if (! isset($codes[$id])) {
                throw new InvalidArgumentException('اتصال حساب به دفتر فروشگاه معتبر نیست.');
            }
            $rows[] = [
                'code' => (string) $codes[$id],
                'name' => $name,
                'book' => round((float) ($totals[$id] ?? 0), 2),
            ];
        }

        return $rows;
    }

    public static function report(int $atelierId, string $date): array
    {
        $ready = Schema::hasTable(self::TABLE);
        $history = [];
        if ($ready) {
            $history = DB::table(self::TABLE)->where('atelier_id', $atelierId)->where('date', $date)
                ->orderByDesc('id')->get(['id', 'balances', 'actor', 'notes', 'created_at', 'difference_count'])
                ->map(function ($record) {
                    $record->balances = json_decode($record->balances, true);
                    return $record;
                })->all();
        }

        return [
            'date' => $date,
            'ready' => $ready,
            'editable' => self::editable($atelierId, $date),
            'accounts' => self::balances($atelierId, $date),
            'history' => $history,
        ];
    }

    public static function compare(array $books, array $counts): array
    {
        $byCode = array_column($counts, null, 'code');
        if (count($counts) !== count($books) || count($byCode) !== count($books)) {
            throw new InvalidArgumentException('برای هر حساب یک مانده واقعی لازم است.');
        }
        foreach ($books as &$row) {
            $input = $byCode[$row['code']] ?? null;
            if (! $input || round((float) $input['book'], 2) !== $row['book']) {
                throw new InvalidArgumentException('مانده دفتر تغییر کرده است. اطلاعات روز را دوباره بخوانید.');
            }
            $row['actual'] = round((float) $input['actual'], 2);
            if ($row['code'] === ChartOfAccountsSeeder::CODE_TILL && $row['actual'] < 0) {
                throw new InvalidArgumentException('مبلغ شمارش صندوق نمی‌تواند منفی باشد.');
            }
            $row['difference'] = round($row['actual'] - $row['book'], 2);
        }
        unset($row);
        return $books;
    }

    public static function record(int $atelierId, string $date, array $input, int $userId, string $actor): void
    {
        DB::transaction(function () use ($atelierId, $date, $input, $userId, $actor) {
            AccountingVoucherService::lockAtelier($atelierId);
            if (! self::editable($atelierId, $date)) {
                throw new InvalidArgumentException('ثبت کنترل مانده برای این روز امکان‌پذیر نیست.');
            }
            $last = DB::table(self::TABLE)->where('atelier_id', $atelierId)->where('date', $date)->max('id');
            if ((int) $last !== (int) $input['previous_id']) {
                throw new InvalidArgumentException('ثبت جدیدی برای این روز وجود دارد. اطلاعات روز را دوباره بخوانید.');
            }
            $rows = self::compare(self::balances($atelierId, $date), $input['accounts']);
            $count = count(array_filter($rows, fn ($row) => $row['difference'] != 0));
            $notes = trim($input['notes'] ?? '');
            if (($last || $count) && $notes === '') {
                throw new InvalidArgumentException('توضیح مغایرت یا دلیل ثبت مجدد را وارد کنید.');
            }
            DB::table(self::TABLE)->insert([
                'atelier_id' => $atelierId, 'date' => $date, 'user_id' => $userId, 'actor' => $actor,
                'notes' => $notes, 'difference_count' => $count,
                'balances' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => Carbon::now('Asia/Tehran'),
            ]);
        });
    }
}
