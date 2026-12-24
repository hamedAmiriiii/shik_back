<?php

namespace App\Http\Controllers;

use App\Models\ShopAccount;
use App\Models\ShopAccountBalanceAdjustment;
use App\Models\ShopAccountTransfer;
use App\Services\ChartOfAccountsSeeder;
use App\Services\ShopAccountBalanceService;
use App\Services\ShopAccountTransactionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Morilog\Jalali\Jalalian;

class ShopAccountController extends Controller
{
    /**
     * لیست حساب‌های فروشگاه و تنخواه‌ها همراه با موجودی.
     * GET /api/shop-accounts
     * GET /api/shop-accounts?type=petty_cash
     */
    public function index(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        ShopAccount::ensureDefaultsForAtelier($atelierId);

        $request->validate([
            'type' => ['sometimes', Rule::in(ShopAccount::TYPES)],
        ]);

        $includeInactive = $request->boolean('include_inactive');
        $forPayment = $request->input('for') === 'payment';
        $accounts = ShopAccount::query()
            ->forAtelier($atelierId)
            ->when(! $includeInactive, fn ($q) => $q->active())
            ->when(
                ! $forPayment && $request->filled('type') && ShopAccount::supportsTypes(),
                fn ($q) => $request->input('type') === ShopAccount::TYPE_SHOP
                    ? $q->shopType()
                    : $q->ofType($request->input('type'))
            )
            ->when(ShopAccount::supportsTypes(), fn ($q) => $q->orderBy('type'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $breakdown = ShopAccountBalanceService::breakdown($atelierId, $accounts->pluck('id')->all());

        return response([
            'data' => $accounts->map(fn (ShopAccount $a) => $this->serialize($a, $breakdown))->values(),
        ], 200);
    }

    /**
     * ایجاد حساب فروشگاه یا تنخواه.
     * POST /api/shop-accounts  { "name": "تنخواه آشپزخانه", "type": "petty_cash" }
     */
    public function store(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'ایجاد حساب فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        ShopAccount::ensureDefaultsForAtelier($atelierId);

        $fields = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('shop_accounts', 'name')->where(fn ($q) => $q->where('atelier_id', $atelierId)->where('is_active', true)),
            ],
            'type' => ['sometimes', Rule::in(ShopAccount::TYPES)],
            'sort_order' => 'sometimes|integer|min:0|max:9999',
        ]);

        $type = $fields['type'] ?? ShopAccount::TYPE_SHOP;
        $supportsTypes = ShopAccount::supportsTypes();

        if ($type === ShopAccount::TYPE_TILL) {
            return response()->json([
                'message' => 'صندوق نقد به‌صورت خودکار ساخته می‌شود و قابل ایجاد دستی نیست.',
            ], 422);
        }

        if ($type === ShopAccount::TYPE_PETTY_CASH && ! $supportsTypes) {
            return response()->json([
                'message' => 'ساختار تنخواه هنوز روی دیتابیس اعمال نشده است. migration یا فایل SQL را اجرا کنید.',
            ], 422);
        }

        $maxSort = (int) ShopAccount::query()
            ->forAtelier($atelierId)
            ->when($supportsTypes, fn ($q) => $q->where('type', $type))
            ->max('sort_order');

        $payload = [
            'atelier_id' => $atelierId,
            'name' => trim($fields['name']),
            'sort_order' => $fields['sort_order'] ?? ($maxSort + 1),
            'legacy_slot' => null,
            'is_active' => true,
        ];
        if ($supportsTypes) {
            $payload['type'] = $type;
        }

        $account = ShopAccount::create($payload);
        ChartOfAccountsSeeder::syncShopAccount($account);

        return response([
            'message' => $type === ShopAccount::TYPE_PETTY_CASH
                ? 'حساب تنخواه ایجاد شد.'
                : 'حساب فروشگاه ایجاد شد.',
            'data' => $this->serialize($account, []),
        ], 201);
    }

    /**
     * ویرایش نام / ترتیب حساب.
     * PUT /api/shop-accounts/{shopAccount}
     */
    public function update(Request $request, ShopAccount $shopAccount)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null || (int) $shopAccount->atelier_id !== $atelierId) {
            return response()->json(['message' => 'یافت نشد'], 404);
        }

        $fields = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('shop_accounts', 'name')
                    ->where(fn ($q) => $q->where('atelier_id', $atelierId)->where('is_active', true))
                    ->ignore($shopAccount->id),
            ],
            'sort_order' => 'sometimes|integer|min:0|max:9999',
            'is_active' => 'sometimes|boolean',
        ]);

        if (array_key_exists('name', $fields)) {
            $shopAccount->name = trim($fields['name']);
        }
        if (array_key_exists('sort_order', $fields)) {
            $shopAccount->sort_order = $fields['sort_order'];
        }
        if (array_key_exists('is_active', $fields)) {
            $shopAccount->is_active = (bool) $fields['is_active'];
        }

        $shopAccount->save();
        ChartOfAccountsSeeder::syncShopAccount($shopAccount);

        $breakdown = ShopAccountBalanceService::breakdown($atelierId, [$shopAccount->id]);

        return response([
            'message' => 'حساب به‌روزرسانی شد.',
            'data' => $this->serialize($shopAccount->fresh(), $breakdown),
        ], 200);
    }

    /**
     * غیرفعال‌سازی حساب (حذف نرم — دادهٔ واریزها و هزینه‌ها حفظ می‌شود).
     * DELETE /api/shop-accounts/{shopAccount}
     */
    public function destroy(Request $request, ShopAccount $shopAccount)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null || (int) $shopAccount->atelier_id !== $atelierId) {
            return response()->json(['message' => 'یافت نشد'], 404);
        }

        if ($shopAccount->isTill()) {
            return response()->json([
                'message' => 'صندوق نقد قابل حذف نیست.',
            ], 422);
        }

        if ($shopAccount->legacy_slot) {
            return response()->json([
                'message' => 'حساب‌های پیش‌فرض (حساب ۱ و حساب ۲) قابل حذف نیستند. می‌توانید نامشان را ویرایش کنید.',
            ], 422);
        }

        $balance = ShopAccountBalanceService::balanceFor($shopAccount);
        if (round(abs($balance), 2) >= 0.01) {
            $kind = $shopAccount->isPettyCash() ? 'تنخواه' : 'حساب';
            $amount = number_format(abs($balance), 0, '.', ',');
            $state = $balance < 0 ? 'بدهکار' : 'مانده';

            return response()->json([
                'message' => "این {$kind} «{$shopAccount->name}» هنوز {$state} {$amount} تومان دارد. اول موجودی را به حساب فروشگاه برگردانید یا صفر کنید، بعد حذف کنید.",
                'balance' => round($balance, 2),
            ], 422);
        }

        $shopAccount->is_active = false;
        $shopAccount->save();
        ChartOfAccountsSeeder::syncShopAccount($shopAccount);

        return response([
            'message' => 'حساب غیرفعال شد.',
            'data' => $this->serialize(
                $shopAccount,
                ShopAccountBalanceService::breakdown($atelierId, [$shopAccount->id])
            ),
        ], 200);
    }

    /**
     * لاگ اصلاح مانده حساب‌ها و تنخواه.
     * GET /api/shop-accounts/balance-adjustments?type=petty_cash|shop|all&limit=100
     */
    public function balanceAdjustments(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if (! Schema::hasTable('shop_account_balance_adjustments')) {
            return response(['data' => []], 200);
        }

        $fields = $request->validate([
            'type' => ['sometimes', Rule::in(['all', 'shop', 'petty_cash', 'till'])],
            'shop_account_id' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:500',
        ]);

        $limit = (int) ($fields['limit'] ?? 100);
        $type = $fields['type'] ?? 'all';
        $accountId = isset($fields['shop_account_id']) ? (int) $fields['shop_account_id'] : 0;

        $query = ShopAccountBalanceAdjustment::query()
            ->forAtelier($atelierId)
            ->with(['shopAccount' => fn ($q) => $q->select('id', 'name', 'type')])
            ->orderByDesc('id')
            ->limit($limit);

        if ($accountId > 0) {
            $query->where('shop_account_id', $accountId);
        } elseif ($type !== 'all' && ShopAccount::supportsTypes()) {
            $query->whereHas('shopAccount', function ($q) use ($type) {
                if ($type === ShopAccount::TYPE_SHOP) {
                    $q->where(function ($inner) {
                        $inner->where('type', ShopAccount::TYPE_SHOP)->orWhereNull('type');
                    });
                } else {
                    $q->where('type', $type);
                }
            });
        }

        $rows = $query->get()->map(function (ShopAccountBalanceAdjustment $row) {
            $account = $row->shopAccount;
            $amount = round((float) $row->amount, 2);
            $before = $row->balance_before !== null ? round((float) $row->balance_before, 2) : null;
            $after = $row->balance_after !== null ? round((float) $row->balance_after, 2) : null;
            $date = $row->date;
            $dateJalali = null;
            if ($date) {
                try {
                    $dateJalali = Jalalian::fromDateTime($date)->format('Y/m/d');
                } catch (\Throwable $e) {
                    $dateJalali = null;
                }
            }
            $createdAt = $row->created_at;
            $createdJalali = null;
            if ($createdAt) {
                try {
                    $createdJalali = Jalalian::fromDateTime($createdAt)->format('Y/m/d H:i');
                } catch (\Throwable $e) {
                    $createdJalali = null;
                }
            }

            return [
                'id' => (int) $row->id,
                'shop_account_id' => (int) $row->shop_account_id,
                'account_name' => $account?->name ?? ('حساب #'.$row->shop_account_id),
                'account_type' => $account?->type ?: ShopAccount::TYPE_SHOP,
                'account_type_label' => $account ? $account->typeLabel() : 'حساب فروشگاه',
                'amount' => $amount,
                'balance_before' => $before,
                'balance_after' => $after,
                'date' => $date ? $date->format('Y-m-d') : null,
                'date_jalali' => $dateJalali,
                'description' => $row->description,
                'user_id' => $row->user_id ? (int) $row->user_id : null,
                'user_name' => $row->user_name,
                'created_at' => $createdAt ? $createdAt->toIso8601String() : null,
                'created_at_jalali' => $createdJalali,
            ];
        })->values();

        return response(['data' => $rows], 200);
    }

    /**
     * گردش کامل ورودی/خروجی یک حساب.
     * GET /api/shop-accounts/{shopAccount}/transactions
     */
    public function transactions(Request $request, ShopAccount $shopAccount)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if ((int) $shopAccount->atelier_id !== $atelierId) {
            return response(['message' => 'یافت نشد'], 404);
        }

        $fields = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:2000',
            'offset' => 'sometimes|integer|min:0|max:100000',
        ]);
        $limit = (int) ($fields['limit'] ?? 30);
        $offset = (int) ($fields['offset'] ?? 0);

        return response(ShopAccountTransactionService::history($shopAccount, $limit, $offset), 200);
    }

    /**
     * لاگ تراکنش‌های تنخواه: شارژ + اصلاح دستی موجودی.
     * GET /api/shop-accounts/petty-cash-transactions?limit=100&shop_account_id=
     */
    public function pettyCashTransactions(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);

        $fields = $request->validate([
            'shop_account_id' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:500',
        ]);

        $limit = (int) ($fields['limit'] ?? 100);
        $accountId = isset($fields['shop_account_id']) ? (int) $fields['shop_account_id'] : 0;
        $events = [];

        if (Schema::hasTable('shop_account_balance_adjustments')) {
            $adjustQuery = ShopAccountBalanceAdjustment::query()
                ->forAtelier($atelierId)
                ->with(['shopAccount' => fn ($q) => $q->select('id', 'name', 'type')])
                ->orderByDesc('id')
                ->limit($limit);

            if ($accountId > 0) {
                $adjustQuery->where('shop_account_id', $accountId);
            } elseif (ShopAccount::supportsTypes()) {
                $adjustQuery->whereHas('shopAccount', function ($q) {
                    $q->where('type', ShopAccount::TYPE_PETTY_CASH);
                });
            }

            foreach ($adjustQuery->get() as $row) {
                $account = $row->shopAccount;
                $createdAt = $row->created_at;
                $createdJalali = null;
                $sortAt = $createdAt ? $createdAt->getTimestamp() : 0;
                if ($createdAt) {
                    try {
                        $createdJalali = Jalalian::fromDateTime($createdAt)->format('Y/m/d H:i');
                    } catch (\Throwable $e) {
                        $createdJalali = null;
                    }
                }
                $date = $row->date;
                $dateJalali = null;
                if ($date) {
                    try {
                        $dateJalali = Jalalian::fromDateTime($date)->format('Y/m/d');
                    } catch (\Throwable $e) {
                        $dateJalali = null;
                    }
                }

                $events[] = [
                    'id' => 'adjust:'.$row->id,
                    'kind' => 'adjust',
                    'kind_label' => 'اصلاح موجودی',
                    'shop_account_id' => (int) $row->shop_account_id,
                    'account_name' => $account?->name ?? ('تنخواه #'.$row->shop_account_id),
                    'account_type' => $account?->type ?: ShopAccount::TYPE_PETTY_CASH,
                    'account_type_label' => $account ? $account->typeLabel() : 'تنخواه',
                    'amount' => round((float) $row->amount, 2),
                    'balance_before' => $row->balance_before !== null ? round((float) $row->balance_before, 2) : null,
                    'balance_after' => $row->balance_after !== null ? round((float) $row->balance_after, 2) : null,
                    'counterparty_name' => null,
                    'title' => null,
                    'date' => $date ? $date->format('Y-m-d') : null,
                    'date_jalali' => $dateJalali,
                    'description' => $row->description,
                    'user_name' => $row->user_name,
                    'created_at' => $createdAt ? $createdAt->toIso8601String() : null,
                    'created_at_jalali' => $createdJalali,
                    '_sort' => $sortAt * 1000 + (int) $row->id,
                ];
            }
        }

        if (Schema::hasTable('shop_account_transfers')) {
            $transferQuery = ShopAccountTransfer::query()
                ->forAtelier($atelierId)
                ->with([
                    'fromAccount:id,name,type',
                    'toAccount:id,name,type',
                ])
                ->orderByDesc('id')
                ->limit($limit);

            if ($accountId > 0) {
                $transferQuery->where('to_shop_account_id', $accountId);
            } elseif (ShopAccount::supportsTypes()) {
                $transferQuery->whereHas('toAccount', function ($q) {
                    $q->where('type', ShopAccount::TYPE_PETTY_CASH);
                });
            }

            foreach ($transferQuery->get() as $transfer) {
                $to = $transfer->toAccount;
                $from = $transfer->fromAccount;
                $rawCreated = $transfer->getAttributes()['created_at'] ?? null;
                $sortAt = 0;
                $createdJalali = null;
                $createdIso = null;
                if ($rawCreated) {
                    try {
                        $carbon = \Carbon\Carbon::parse($rawCreated)->setTimezone('Asia/Tehran');
                        $sortAt = $carbon->getTimestamp();
                        $createdJalali = Jalalian::fromCarbon($carbon)->format('Y/m/d H:i');
                        $createdIso = $carbon->toIso8601String();
                    } catch (\Throwable $e) {
                        $createdJalali = is_string($transfer->created_at) ? $transfer->created_at : null;
                    }
                }
                $rawDate = $transfer->getAttributes()['date'] ?? null;
                $dateJalali = null;
                $dateGregorian = null;
                if ($rawDate) {
                    try {
                        $dateCarbon = \Carbon\Carbon::parse($rawDate);
                        $dateGregorian = $dateCarbon->format('Y-m-d');
                        $dateJalali = Jalalian::fromDateTime($dateCarbon)->format('Y/m/d');
                    } catch (\Throwable $e) {
                        $dateJalali = is_string($transfer->date) ? str_replace('-', '/', (string) $transfer->date) : null;
                    }
                }

                $title = trim((string) ($transfer->title ?? ''));
                $desc = trim((string) ($transfer->description ?? ''));
                $fromName = $from?->name;

                $events[] = [
                    'id' => 'charge:'.$transfer->id,
                    'kind' => 'charge',
                    'kind_label' => 'شارژ',
                    'shop_account_id' => (int) $transfer->to_shop_account_id,
                    'account_name' => $to?->name ?? ('تنخواه #'.$transfer->to_shop_account_id),
                    'account_type' => $to?->type ?: ShopAccount::TYPE_PETTY_CASH,
                    'account_type_label' => $to ? $to->typeLabel() : 'تنخواه',
                    'amount' => round((float) $transfer->amount, 2),
                    'balance_before' => null,
                    'balance_after' => null,
                    'counterparty_name' => $fromName,
                    'title' => $title !== '' ? $title : 'شارژ تنخواه',
                    'date' => $dateGregorian,
                    'date_jalali' => $dateJalali,
                    'description' => $desc !== '' ? $desc : null,
                    'user_name' => $transfer->user_name,
                    'created_at' => $createdIso,
                    'created_at_jalali' => $createdJalali,
                    '_sort' => $sortAt * 1000 + (int) $transfer->id,
                ];
            }
        }

        usort($events, function (array $a, array $b) {
            return ($b['_sort'] ?? 0) <=> ($a['_sort'] ?? 0);
        });

        $events = array_slice($events, 0, $limit);
        foreach ($events as &$event) {
            unset($event['_sort']);
        }
        unset($event);

        return response(['data' => array_values($events)], 200);
    }

    /**
     * موجودی عملیاتی و دفتر هر حساب را به رقم واقعی می‌رساند.
     * POST /api/shop-accounts/set-balances
     */
    public function setBalances(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'تنظیم مانده فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        $fields = $request->validate([
            'date' => 'nullable|string',
            'description' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.shop_account_id' => 'required|integer|min:1',
            'items.*.target_balance' => 'required|numeric',
        ]);

        $actor = $this->shopRequestActor($request);
        $userName = null;
        $userId = null;
        if ($actor) {
            $userId = (int) ($actor->id ?? 0) ?: null;
            $name = trim((string) (($actor->name ?? '').' '.($actor->last_name ?? '')));
            $userName = $name !== '' ? $name : (string) ($actor->phone ?? null);
        }

        try {
            $date = \App\Services\ShopAccountBalanceSetService::parseDate($fields['date'] ?? null);
            $result = \App\Services\ShopAccountBalanceSetService::apply(
                $atelierId,
                $fields['items'],
                $date,
                $fields['description'] ?? null,
                ['user_id' => $userId, 'user_name' => $userName]
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $ids = [];
        foreach ($fields['items'] as $item) {
            $ids[] = (int) $item['shop_account_id'];
        }
        $accounts = ShopAccount::query()->forAtelier($atelierId)->whereIn('id', $ids)->orderBy('id')->get();
        $breakdown = ShopAccountBalanceService::breakdown($atelierId, $ids);

        return response([
            'ok' => true,
            'message' => $result['voucher']
                ? 'ماندهٔ حساب‌ها و دفتر با رقم واقعی یکی شد.'
                : 'ماندهٔ عملیاتی حساب‌ها اصلاح شد.',
            'data' => [
                'accounts' => $accounts->map(fn (ShopAccount $a) => $this->serialize($a, $breakdown))->values(),
                'items' => $result['items'],
                'voucher' => $result['voucher'] ? $result['voucher']->toApiArray() : null,
            ],
        ], 201);
    }

    /**
     * @param  array<int, array<string, float>>  $breakdown
     * @return array<string, mixed>
     */
    protected function serialize(ShopAccount $account, array $breakdown): array
    {
        $row = $breakdown[$account->id] ?? [];

        return [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->type ?: ShopAccount::TYPE_SHOP,
            'type_label' => $account->typeLabel(),
            'is_petty_cash' => $account->isPettyCash(),
            'is_till' => $account->isTill(),
            'can_receive_recon_deposit' => ! $account->isTill() && ! $account->isPettyCash(),
            'sort_order' => (int) $account->sort_order,
            'legacy_slot' => $account->legacy_slot,
            'is_active' => (bool) $account->is_active,
            'balance' => round((float) ($row['balance'] ?? 0), 2),
            'deposits_total' => round((float) ($row['deposits'] ?? 0), 2),
            'charged_total' => round((float) ($row['transfers_in'] ?? 0), 2),
            'transferred_out_total' => round((float) ($row['transfers_out'] ?? 0), 2),
            'expenses_total' => round((float) ($row['expenses'] ?? 0), 2),
            'invoices_total' => round((float) ($row['invoices'] ?? 0), 2),
            'manual_purchases_total' => round((float) ($row['manual_purchases'] ?? 0), 2),
            'manual_sales_total' => round((float) ($row['manual_sales'] ?? 0), 2),
            'sale_return_refunds_total' => round((float) ($row['sale_return_refunds'] ?? 0), 2),
            'partner_settlements_total' => round((float) ($row['partner_settlements'] ?? 0), 2),
            'partner_capital_total' => round((float) ($row['partner_capital'] ?? 0), 2),
            'adjustments_total' => round((float) ($row['adjustments'] ?? 0), 2),
        ];
    }
}
