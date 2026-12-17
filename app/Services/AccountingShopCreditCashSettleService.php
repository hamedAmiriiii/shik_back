<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\Expense;
use App\Models\ShopAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * هزینه‌های نسیه‌ای که واقعاً از پول مغازه پرداخت شده‌اند را
 * با بستن بدهی ذینفع و کاهش نقد/بانک مغازه تسویه می‌کند.
 */
class AccountingShopCreditCashSettleService
{
    public const SOURCE_TYPE = AccountingVoucher::SOURCE_BALANCE_ADJUST;

    public const SOURCE_ID_BASE = 480101;

    /**
     * @param  array<int, string>  $userNames
     * @return array{
     *   dry_run: bool,
     *   expense_count: int,
     *   total_amount: float,
     *   by_user: array<string, array{cnt:int, sum:float}>,
     *   shop_account_id: int,
     *   shop_account_name: string,
     *   cash_account_code: string,
     *   voucher_id: ?int,
     *   already_done: bool,
     *   message: string
     * }
     */
    public static function settle(
        int $atelierId,
        array $userNames,
        ?int $shopAccountId = null,
        bool $dryRun = false
    ): array {
        if ($atelierId <= 0) {
            throw new RuntimeException('فروشگاه نامعتبر است.');
        }
        if (! AccountingLedger::ready()) {
            throw new RuntimeException('جدول سند حسابداری آماده نیست.');
        }

        $userNames = array_values(array_filter(array_map(
            static fn ($n) => trim((string) $n),
            $userNames
        )));
        if ($userNames === []) {
            throw new RuntimeException('حداقل یک ثبت‌کننده لازم است.');
        }

        ChartOfAccountsSeeder::ensureForAtelier($atelierId);

        $shop = self::resolveShopAccount($atelierId, $shopAccountId);
        $cashAccountId = AccountingLedger::shopCashAccountId($atelierId, (int) $shop->id);
        $cashCode = (string) (DB::table('accounting_accounts')->where('id', $cashAccountId)->value('code') ?? '');

        $sourceId = self::SOURCE_ID_BASE + ($atelierId % 100000);
        $existing = AccountingVoucherService::findPosted(
            $atelierId,
            self::SOURCE_TYPE,
            $sourceId
        );

        $query = Expense::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('user_name', $userNames)
            ->where('payment_status', DocumentPaymentService::STATUS_UNPAID);

        if (Schema::hasColumn('expenses', 'payment_method')) {
            $query->where(function ($q) {
                $q->where('payment_method', DocumentPaymentService::METHOD_CREDIT)
                    ->orWhereNull('payment_method');
            });
        }

        $expenses = $query->orderBy('id')->get();
        $byUser = [];
        $total = 0.0;
        foreach ($expenses as $expense) {
            $name = (string) ($expense->user_name ?: '(خالی)');
            if (! isset($byUser[$name])) {
                $byUser[$name] = ['cnt' => 0, 'sum' => 0.0];
            }
            $amt = round((float) $expense->amount, 2);
            $byUser[$name]['cnt']++;
            $byUser[$name]['sum'] = round($byUser[$name]['sum'] + $amt, 0);
            $total = round($total + $amt, 2);
        }

        $base = [
            'dry_run' => $dryRun,
            'expense_count' => $expenses->count(),
            'total_amount' => $total,
            'by_user' => $byUser,
            'shop_account_id' => (int) $shop->id,
            'shop_account_name' => (string) $shop->name,
            'cash_account_code' => $cashCode,
            'voucher_id' => null,
            'already_done' => false,
            'message' => '',
        ];

        if ($existing) {
            $base['voucher_id'] = (int) $existing->id;
            $base['already_done'] = true;
            $base['message'] = 'این تسویه قبلاً ثبت شده است.';

            return $base;
        }

        if ($dryRun || $expenses->isEmpty() || $total < 0.01) {
            $base['message'] = $expenses->isEmpty()
                ? 'هزینه نسیه unpaid برای این ثبت‌کننده‌ها پیدا نشد.'
                : "dry-run: {$expenses->count()} هزینه / {$total} از «{$shop->name}» ({$cashCode})";

            return $base;
        }

        $apId = AccountingLedger::mapped($atelierId, 'document_payment.ap');
        $today = Carbon::now('Asia/Tehran')->toDateString();

        try {
            $voucher = DB::transaction(function () use (
                $atelierId,
                $expenses,
                $total,
                $apId,
                $cashAccountId,
                $today,
                $sourceId,
                $userNames,
                $shop
            ) {
                $voucher = AccountingVoucherService::post(
                    $atelierId,
                    $today,
                    'تسویه نسیه از نقد مغازه — '.implode('، ', $userNames),
                    self::SOURCE_TYPE,
                    $sourceId,
                    [
                        [
                            'account_id' => $apId,
                            'debit' => $total,
                            'credit' => 0,
                            'description' => 'بستن بدهی ذینفع (پرداخت از پول مغازه)',
                        ],
                        [
                            'account_id' => $cashAccountId,
                            'debit' => 0,
                            'credit' => $total,
                            'description' => 'پرداخت از '.$shop->name,
                        ],
                    ]
                );

                $ids = $expenses->pluck('id')->all();
                $update = [
                    'payment_status' => DocumentPaymentService::STATUS_PAID,
                    'paid_at' => $today,
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('expenses', 'payment_method')) {
                    $update['payment_method'] = DocumentPaymentService::METHOD_ACCOUNT;
                }
                if (Schema::hasColumn('expenses', 'shop_account_id')) {
                    $update['shop_account_id'] = (int) $shop->id;
                }
                Expense::query()
                    ->where('atelier_id', $atelierId)
                    ->whereIn('id', $ids)
                    ->update($update);

                if (Schema::hasTable('document_payments')) {
                    $payUpdate = [
                        'settled' => 1,
                        'updated_at' => now(),
                    ];
                    if (Schema::hasColumn('document_payments', 'shop_account_id')) {
                        $payUpdate['shop_account_id'] = (int) $shop->id;
                    }
                    if (Schema::hasColumn('document_payments', 'method')) {
                        $payUpdate['method'] = DocumentPaymentService::METHOD_ACCOUNT;
                    }
                    DB::table('document_payments')
                        ->where('atelier_id', $atelierId)
                        ->whereIn('expense_id', $ids)
                        ->where('settled', 0)
                        ->update($payUpdate);
                }

                return $voucher;
            });
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $base['voucher_id'] = (int) $voucher->id;
        $base['message'] = "تسویه شد — {$expenses->count()} هزینه / {$total} از «{$shop->name}»";

        return $base;
    }

    protected static function resolveShopAccount(int $atelierId, ?int $shopAccountId): ShopAccount
    {
        if ($shopAccountId && $shopAccountId > 0) {
            $shop = ShopAccount::query()
                ->forAtelier($atelierId)
                ->where('id', $shopAccountId)
                ->where('is_active', true)
                ->first();
            if (! $shop) {
                throw new RuntimeException('حساب فروشگاه یافت نشد.');
            }
            if ($shop->isTill()) {
                throw new RuntimeException('برای این تسویه صندوق را انتخاب نکن؛ حساب ۱ یا ۲ (بانک) را بگذار.');
            }

            return $shop;
        }

        $shop = ShopAccount::query()
            ->forAtelier($atelierId)
            ->where('is_active', true)
            ->where('legacy_slot', 'account_1')
            ->first();
        if (! $shop) {
            $shop = ShopAccount::query()
                ->forAtelier($atelierId)
                ->where('is_active', true)
                ->where('type', 'shop')
                ->orderBy('sort_order')
                ->first();
        }
        if (! $shop) {
            throw new RuntimeException('هیچ حساب بانکی/فروشگاهی فعالی پیدا نشد.');
        }

        return $shop;
    }
}
