<?php

namespace App\Http\Controllers;

use App\Models\ShopPartner;
use App\Models\ShopPartnerActivityLog;
use App\Models\ShopPartnerCapitalMovement;
use App\Models\ShopPartnerSettlement;
use App\Services\AccountingPartnerSettlementPoster;
use App\Services\ShopPartnerCapitalService;
use App\Services\ShopPartnerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class ShopPartnerController extends Controller
{
    public function index(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if (! ShopPartner::tableReady()) {
            return response(['data' => [], 'message' => 'جداول شرکا هنوز ساخته نشده است.'], 200);
        }

        $activeOnly = $request->boolean('active_only');

        return response([
            'data' => ShopPartnerService::listPartners($atelierId, $activeOnly),
            'total_capital' => round(
                (float) ShopPartner::query()->forAtelier($atelierId)->active()->sum('capital_amount'),
                2
            ),
        ], 200);
    }

    public function store(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'ثبت شریک فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }
        if (! ShopPartner::tableReady()) {
            return response(['message' => 'جداول شرکا آماده نیست. SQL را اجرا کنید.'], 422);
        }

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'capital_amount' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
            'record_cash' => 'nullable|boolean',
            'shop_account_id' => 'nullable|integer|exists:shop_accounts,id',
        ]);

        $capital = round((float) $fields['capital_amount'], 2);
        $recordCash = $this->wantsCapitalCash($request, $capital >= 0.01);
        $actor = $this->settlementActor($request);

        try {
            $partner = DB::transaction(function () use ($atelierId, $fields, $capital, $recordCash, $actor) {
                $partner = ShopPartner::create([
                    'atelier_id' => $atelierId,
                    'name' => trim($fields['name']),
                    'phone' => $fields['phone'] ?? null,
                    'capital_amount' => $capital,
                    'is_active' => array_key_exists('is_active', $fields) ? (bool) $fields['is_active'] : true,
                    'notes' => $fields['notes'] ?? null,
                ]);

                $movement = null;
                if ($recordCash && $capital >= 0.01) {
                    $movement = ShopPartnerCapitalService::recordCashChange(
                        $atelierId,
                        $partner,
                        0,
                        $capital,
                        [
                            'shop_account_id' => $fields['shop_account_id'] ?? null,
                            'user_name' => $actor['user_name'],
                            'notes' => $fields['notes'] ?? null,
                        ]
                    );
                }

                $serialized = ShopPartnerService::serializePartner($partner->fresh());
                $shares = ShopPartnerService::shareSnapshot($atelierId);
                $cashNote = $this->capitalCashNote($movement, $recordCash, $capital >= 0.01);
                ShopPartnerActivityLog::record([
                    'atelier_id' => $atelierId,
                    'action' => ShopPartnerActivityLog::ACTION_PARTNER_CREATE,
                    'user_id' => $actor['user_id'],
                    'user_name' => $actor['user_name'],
                    'partner_id' => (int) $partner->id,
                    'message' => sprintf(
                        'ثبت شریک «%s» با سرمایه %s تومان (سهم %s٪)%s',
                        $serialized['name'],
                        number_format((float) $serialized['capital_amount'], 0),
                        rtrim(rtrim(number_format((float) $serialized['share_percent'], 4, '.', ''), '0'), '.'),
                        $cashNote !== '' ? ' · '.$cashNote : ''
                    ),
                    'payload' => [
                        'partner' => $serialized,
                        'shares_after' => $shares,
                        'capital_movement' => $this->serializeCapitalMovement($movement),
                        'record_cash' => $recordCash,
                    ],
                ]);

                return $partner;
            });
        } catch (InvalidArgumentException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }

        return response([
            'message' => $recordCash && $capital >= 0.01
                ? 'شریک ثبت شد و پول سرمایه به حساب و دفتر نشست.'
                : 'شریک ثبت شد.',
            'data' => ShopPartnerService::serializePartner($partner->fresh()),
        ], 201);
    }

    public function update(Request $request, ShopPartner $shopPartner)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'ویرایش فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }
        if ((int) $shopPartner->atelier_id !== (int) $atelierId) {
            return response(['message' => 'این شریک متعلق به فروشگاه شما نیست.'], 403);
        }

        $fields = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'capital_amount' => 'sometimes|required|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
            'record_cash' => 'nullable|boolean',
            'shop_account_id' => 'nullable|integer|exists:shop_accounts,id',
        ]);

        $sharesBefore = ShopPartnerService::shareSnapshot($atelierId);
        $before = ShopPartnerService::serializePartner($shopPartner);
        $capitalBefore = round((float) $shopPartner->capital_amount, 2);
        $capitalAfter = isset($fields['capital_amount'])
            ? round((float) $fields['capital_amount'], 2)
            : $capitalBefore;
        $capitalChanged = abs($capitalAfter - $capitalBefore) >= 0.01;
        $recordCash = $capitalChanged && $this->wantsCapitalCash($request, true);
        $actor = $this->settlementActor($request);

        try {
            $after = DB::transaction(function () use (
                $atelierId,
                $shopPartner,
                $fields,
                $before,
                $sharesBefore,
                $capitalBefore,
                $capitalAfter,
                $capitalChanged,
                $recordCash,
                $actor
            ) {
                if (isset($fields['name'])) {
                    $shopPartner->name = trim($fields['name']);
                }
                if (array_key_exists('phone', $fields)) {
                    $shopPartner->phone = $fields['phone'];
                }
                if (isset($fields['capital_amount'])) {
                    $shopPartner->capital_amount = $capitalAfter;
                }
                if (array_key_exists('is_active', $fields)) {
                    $shopPartner->is_active = (bool) $fields['is_active'];
                }
                if (array_key_exists('notes', $fields)) {
                    $shopPartner->notes = $fields['notes'];
                }
                $shopPartner->save();

                $movement = null;
                if ($recordCash) {
                    $movement = ShopPartnerCapitalService::recordCashChange(
                        $atelierId,
                        $shopPartner->fresh(),
                        $capitalBefore,
                        $capitalAfter,
                        [
                            'shop_account_id' => $fields['shop_account_id'] ?? null,
                            'user_name' => $actor['user_name'],
                            'notes' => $fields['notes'] ?? null,
                        ]
                    );
                }

                $after = ShopPartnerService::serializePartner($shopPartner->fresh());
                $sharesAfter = ShopPartnerService::shareSnapshot($atelierId);
                $changes = $this->partnerFieldChanges($before, $after);
                $messageParts = [];
                foreach ($changes as $key => $diff) {
                    if ($key === 'capital_amount') {
                        $messageParts[] = sprintf(
                            'سرمایه %s → %s',
                            number_format((float) $diff['from'], 0),
                            number_format((float) $diff['to'], 0)
                        );
                    } elseif ($key === 'share_percent') {
                        $messageParts[] = sprintf('سهم %s٪ → %s٪', $diff['from'], $diff['to']);
                    } elseif ($key === 'is_active') {
                        $messageParts[] = ($diff['to'] ? 'فعال شد' : 'غیرفعال شد');
                    } elseif ($key === 'name') {
                        $messageParts[] = sprintf('نام «%s» → «%s»', $diff['from'], $diff['to']);
                    } elseif ($key === 'phone') {
                        $messageParts[] = 'تغییر موبایل';
                    } elseif ($key === 'notes') {
                        $messageParts[] = 'تغییر یادداشت';
                    }
                }
                $cashNote = $this->capitalCashNote($movement, $recordCash, $capitalChanged);
                if ($cashNote !== '') {
                    $messageParts[] = $cashNote;
                }
                if ($messageParts === []) {
                    $messageParts[] = 'بدون تغییر مؤثر';
                }

                ShopPartnerActivityLog::record([
                    'atelier_id' => $atelierId,
                    'action' => ShopPartnerActivityLog::ACTION_PARTNER_UPDATE,
                    'user_id' => $actor['user_id'],
                    'user_name' => $actor['user_name'],
                    'partner_id' => (int) $shopPartner->id,
                    'message' => 'ویرایش «'.$after['name'].'»: '.implode(' · ', $messageParts),
                    'payload' => [
                        'before' => $before,
                        'after' => $after,
                        'changes' => $changes,
                        'shares_before' => $sharesBefore,
                        'shares_after' => $sharesAfter,
                        'capital_movement' => $this->serializeCapitalMovement($movement),
                        'record_cash' => $recordCash,
                    ],
                ]);

                return $after;
            });
        } catch (InvalidArgumentException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }

        return response([
            'message' => $recordCash
                ? 'شریک به‌روز شد و گردش پول سرمایه در حساب و دفتر ثبت شد.'
                : 'شریک به‌روز شد.',
            'data' => $after,
        ], 200);
    }

    public function destroy(Request $request, ShopPartner $shopPartner)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'حذف فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }
        if ((int) $shopPartner->atelier_id !== (int) $atelierId) {
            return response(['message' => 'این شریک متعلق به فروشگاه شما نیست.'], 403);
        }

        $postedCapital = ShopPartnerCapitalService::netPostedCapital($atelierId, (int) $shopPartner->id);
        if ($postedCapital >= 0.01) {
            return response([
                'message' => 'این شریک سرمایه ثبت‌شده در حساب دارد. اول سرمایه را با برداشت از حساب صفر کنید.',
            ], 422);
        }

        $sharesBefore = ShopPartnerService::shareSnapshot($atelierId);
        $before = ShopPartnerService::serializePartner($shopPartner);
        $partnerId = (int) $shopPartner->id;
        $shopPartner->delete();
        if (ShopPartnerCapitalMovement::tableReady()) {
            ShopPartnerCapitalMovement::query()
                ->where('atelier_id', $atelierId)
                ->where('partner_id', $partnerId)
                ->update(['partner_id' => null]);
        }
        $sharesAfter = ShopPartnerService::shareSnapshot($atelierId);
        $actor = $this->settlementActor($request);

        ShopPartnerActivityLog::record([
            'atelier_id' => $atelierId,
            'action' => ShopPartnerActivityLog::ACTION_PARTNER_DELETE,
            'user_id' => $actor['user_id'],
            'user_name' => $actor['user_name'],
            'partner_id' => $partnerId,
            'message' => sprintf(
                'حذف شریک «%s» (سرمایه %s · سهم %s٪)',
                $before['name'],
                number_format((float) $before['capital_amount'], 0),
                rtrim(rtrim(number_format((float) $before['share_percent'], 4, '.', ''), '0'), '.')
            ),
            'payload' => [
                'partner' => $before,
                'shares_before' => $sharesBefore,
                'shares_after' => $sharesAfter,
            ],
        ]);

        return response(['message' => 'شریک حذف شد.'], 200);
    }

    public function profitPreview(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        $request->validate([
            'to' => 'nullable|date',
        ]);

        return response(ShopPartnerService::profitPreview(
            $atelierId,
            $request->input('to')
        ), 200);
    }

    public function settle(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'تقسیم سود فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }

        $fields = $request->validate([
            'shop_account_id' => 'required|integer|exists:shop_accounts,id',
            'to' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        $accountError = $this->paymentAccountError($atelierId, $fields['shop_account_id']);
        if ($accountError) {
            return response(['message' => $accountError], 422);
        }

        $actor = $this->settlementActor($request);
        try {
            $settlement = ShopPartnerService::settle($atelierId, [
                'shop_account_id' => (int) $fields['shop_account_id'],
                'to' => $fields['to'] ?? null,
                'notes' => $fields['notes'] ?? null,
                'user_name' => $actor['user_name'],
                'user_id' => $actor['user_id'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'تقسیم سود ثبت شد و از حساب برداشت شد.',
            'data' => $this->serializeSettlement($settlement),
        ], 201);
    }

    public function settlePartner(Request $request, ShopPartner $shopPartner)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'پرداخت سود فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }
        if ((int) $shopPartner->atelier_id !== (int) $atelierId) {
            return response(['message' => 'این شریک متعلق به فروشگاه شما نیست.'], 403);
        }

        $fields = $request->validate([
            'shop_account_id' => 'required|integer|exists:shop_accounts,id',
            'to' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        $accountError = $this->paymentAccountError($atelierId, $fields['shop_account_id']);
        if ($accountError) {
            return response(['message' => $accountError], 422);
        }

        $actor = $this->settlementActor($request);
        try {
            $settlement = ShopPartnerService::settlePartner($atelierId, (int) $shopPartner->id, [
                'shop_account_id' => (int) $fields['shop_account_id'],
                'to' => $fields['to'] ?? null,
                'notes' => $fields['notes'] ?? null,
                'user_name' => $actor['user_name'],
                'user_id' => $actor['user_id'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'پرداخت سود شریک ثبت شد.',
            'data' => $this->serializeSettlement($settlement),
        ], 201);
    }

    protected function wantsCapitalCash(Request $request, bool $default): bool
    {
        if (! $request->exists('record_cash')) {
            return $default;
        }

        return $request->boolean('record_cash');
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function serializeCapitalMovement(?ShopPartnerCapitalMovement $movement): ?array
    {
        if (! $movement) {
            return null;
        }

        $account = $movement->shopAccount;

        return [
            'id' => (int) $movement->id,
            'direction' => (string) $movement->direction,
            'amount' => round((float) $movement->amount, 2),
            'shop_account_id' => (int) $movement->shop_account_id,
            'shop_account_name' => $account ? (string) $account->name : null,
            'occurred_on' => optional($movement->occurred_on)->toDateString(),
            'occurred_on_jalali' => $movement->occurred_on_jalali,
        ];
    }

    protected function capitalCashNote(?ShopPartnerCapitalMovement $movement, bool $recordCash, bool $capitalTouched): string
    {
        if ($movement) {
            $accountName = $movement->shopAccount?->name ?: 'حساب';
            $amount = number_format((float) $movement->amount, 0);
            if ($movement->isIncoming()) {
                return 'واریز '.$amount.' تومان به '.$accountName;
            }

            return 'برداشت '.$amount.' تومان از '.$accountName;
        }
        if ($capitalTouched && ! $recordCash) {
            return 'فقط اصلاح عدد سهم، بدون جابه‌جایی پول';
        }

        return '';
    }

    /**
     * @return array{user_id: int|null, user_name: string|null}
     */
    protected function settlementActor(Request $request): array
    {
        try {
            $user = $this->requireStaffShopUser($request);

            return [
                'user_id' => (int) $user->id,
                'user_name' => trim($user->name.' '.$user->last_name) ?: null,
            ];
        } catch (\Throwable $e) {
            return ['user_id' => null, 'user_name' => null];
        }
    }

    protected function settlementActorName(Request $request): ?string
    {
        return $this->settlementActor($request)['user_name'];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    protected function partnerFieldChanges(array $before, array $after): array
    {
        $keys = ['name', 'phone', 'capital_amount', 'share_percent', 'is_active', 'notes'];
        $changes = [];
        foreach ($keys as $key) {
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            if ($key === 'capital_amount' || $key === 'share_percent') {
                if (round((float) $from, 4) !== round((float) $to, 4)) {
                    $changes[$key] = ['from' => $from, 'to' => $to];
                }
                continue;
            }
            if ($from != $to) {
                $changes[$key] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    public function settlements(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if (! ShopPartnerSettlement::tableReady()) {
            return response(['data' => []], 200);
        }

        $rows = ShopPartnerSettlement::query()
            ->where('atelier_id', $atelierId)
            ->with(['lines', 'shopAccount:id,name,type'])
            ->orderByDesc('settled_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (ShopPartnerSettlement $s) => $this->serializeSettlement($s))
            ->values();

        return response(['data' => $rows], 200);
    }

    public function showSettlement(Request $request, ShopPartnerSettlement $settlement)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if ((int) $settlement->atelier_id !== (int) $atelierId) {
            return response(['message' => 'این تسویه متعلق به فروشگاه شما نیست.'], 403);
        }

        $settlement->load(['lines', 'shopAccount:id,name,type']);

        return response(['data' => $this->serializeSettlement($settlement)], 200);
    }

    public function destroySettlement(Request $request, ShopPartnerSettlement $settlement)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response(['message' => 'حذف فقط با حساب پرسنل فروشگاه امکان‌پذیر است.'], 422);
        }
        if ((int) $settlement->atelier_id !== (int) $atelierId) {
            return response(['message' => 'این تسویه متعلق به فروشگاه شما نیست.'], 403);
        }

        $settlement->load(['lines', 'shopAccount:id,name,type']);
        $snapshot = $this->serializeSettlement($settlement);
        $settlementId = (int) $settlement->id;
        $actor = $this->settlementActor($request);
        $lineNames = collect($snapshot['lines'] ?? [])->pluck('partner_name')->filter()->implode('، ');

        DB::transaction(function () use ($settlement, $atelierId, $actor, $snapshot, $settlementId, $lineNames) {
            AccountingPartnerSettlementPoster::reverse($settlement);
            $settlement->lines()->delete();
            $settlement->delete();

            ShopPartnerActivityLog::record([
                'atelier_id' => $atelierId,
                'action' => ShopPartnerActivityLog::ACTION_SETTLEMENT_DELETE,
                'user_id' => $actor['user_id'],
                'user_name' => $actor['user_name'],
                'settlement_id' => $settlementId,
                'message' => sprintf(
                    'حذف تسویه #%d (%s) — %s تومان',
                    $settlementId,
                    $lineNames !== '' ? $lineNames : 'بدون خط',
                    number_format((float) ($snapshot['total_distributed'] ?? 0), 0)
                ),
                'payload' => [
                    'settlement' => $snapshot,
                ],
            ]);
        });

        return response(['message' => 'تسویه حذف و سند حسابداری برگشت خورد.'], 200);
    }

    public function activityLog(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        if (! ShopPartnerActivityLog::tableReady()) {
            return response([
                'data' => [],
                'message' => 'جدول لاگ شرکا هنوز ساخته نشده است. SQL را اجرا کنید.',
            ], 200);
        }

        $limit = min(200, max(1, (int) $request->input('limit', 100)));
        $rows = ShopPartnerActivityLog::query()
            ->forAtelier($atelierId)
            ->with('user:id,name,last_name')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (ShopPartnerActivityLog $log) => $log->toApiArray())
            ->values();

        return response(['data' => $rows], 200);
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeSettlement(ShopPartnerSettlement $settlement): array
    {
        $account = $settlement->shopAccount;

        return [
            'id' => (int) $settlement->id,
            'atelier_id' => (int) $settlement->atelier_id,
            'settled_at' => optional($settlement->settled_at)->toDateString(),
            'settled_at_jalali' => $settlement->settled_at_jalali,
            'period_from' => optional($settlement->period_from)->toDateString(),
            'period_from_jalali' => $settlement->period_from_jalali,
            'period_to' => optional($settlement->period_to)->toDateString(),
            'period_to_jalali' => $settlement->period_to_jalali,
            'net_profit' => round((float) $settlement->net_profit, 2),
            'total_distributed' => round((float) $settlement->total_distributed, 2),
            'shop_account_id' => $settlement->shop_account_id ? (int) $settlement->shop_account_id : null,
            'shop_account' => $account ? [
                'id' => (int) $account->id,
                'name' => $account->name,
                'type' => $account->type,
            ] : null,
            'user_name' => $settlement->user_name,
            'notes' => $settlement->notes,
            'lines' => $settlement->lines->map(function ($line) {
                return [
                    'id' => (int) $line->id,
                    'partner_id' => $line->partner_id ? (int) $line->partner_id : null,
                    'partner_name' => $line->partner_name,
                    'capital_amount' => round((float) $line->capital_amount, 2),
                    'share_percent' => round((float) $line->share_percent, 4),
                    'amount' => round((float) $line->amount, 2),
                ];
            })->values()->all(),
            'created_at' => $settlement->created_at,
        ];
    }
}
