<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Models\Purchase;
use App\Models\PurchaseDebtPayment;
use App\Models\ShopAccount;
use App\Models\PurchasedProduct;
use App\Models\Product;
use App\Models\UserShiksho;
use App\Services\AccountingMiscPoster;
use App\Services\AccountingSalePoster;
use App\Services\DailyTicketNumberService;
use App\Services\PartyPaymentTransactionService;
use App\Tools\PhoneTools;
use App\Tools\PriceTools;
use App\Tools\ProductQuantityTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PurchaseDebtController extends Controller
{
    /**
     * بدهی دستی یک مشتری؛ در بدهکاران می‌آید و با همان تسویهٔ نسیه بسته می‌شود.
     */
    public function store(Request $request)
    {
        $this->requireStaffShopUser($request);
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'ثبت بدهی فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        if ($request->has('phone')) {
            $request->merge([
                'phone' => PhoneTools::normalizeIranPhone($request->input('phone')),
            ]);
        }

        $fields = $request->validate([
            'phone' => 'required|string|regex:/^09\d{9}$/',
            'amount' => 'required|numeric|min:1',
            'name' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:255',
        ]);

        $amount = PriceTools::roundToman((float) $fields['amount']);
        if ($amount < 1) {
            return response()->json(['message' => 'مبلغ بدهی باید حداقل ۱ تومان باشد.'], 422);
        }

        $phone = (string) $fields['phone'];
        $note = trim((string) ($fields['note'] ?? ''));
        $title = $note !== '' ? $note : 'بدهی دستی';
        $name = trim((string) ($fields['name'] ?? ''));

        $actor = $this->shopRequestActor($request);
        $sellerFields = [];
        if ($actor instanceof \App\Models\User && Schema::hasColumn('purchases', 'sold_by_name')) {
            $sellerName = $actor->shopDisplayName();
            $sellerFields['sold_by_name'] = $sellerName !== '' ? $sellerName : null;
            if (Schema::hasColumn('purchases', 'sold_by_user_id')) {
                $sellerFields['sold_by_user_id'] = (int) $actor->id;
            }
        }

        $purchase = DB::transaction(function () use ($atelierId, $phone, $amount, $title, $name, $sellerFields) {
            if ($name !== '' && Schema::hasTable('user_shiksho')) {
                $create = [
                    'credit' => 0,
                    'installment_credit' => 0,
                    'credit_last_updated_at' => now(),
                ];
                if (Schema::hasColumn('user_shiksho', 'name')) {
                    $create['name'] = $name;
                }
                $customer = UserShiksho::firstOrCreate(
                    ['phone' => $phone, 'atelier_id' => $atelierId],
                    $create
                );
                if (! $customer->wasRecentlyCreated
                    && Schema::hasColumn('user_shiksho', 'name')
                    && trim((string) $customer->name) === ''
                ) {
                    $customer->name = $name;
                    $customer->save();
                }
            }

            $purchase = Purchase::create(array_merge([
                'phone' => $phone,
                'total_amount' => $amount,
                'discount_amount' => 0,
                'credit_used' => 0,
                'credit_earned' => 0,
                'payment_type' => 'debt',
                'card_amount' => 0,
                'cash_amount' => 0,
                'is_debt_settled' => false,
                'atelier_id' => $atelierId,
            ], $sellerFields));
            DailyTicketNumberService::assign($purchase);

            PurchasedProduct::create([
                'purchase_id' => $purchase->id,
                'product_id' => null,
                'item_name' => $title,
                'quantity' => 1,
                'purchase_price' => 0,
                'sale_price' => $amount,
            ]);

            $purchase->load('purchasedProducts');
            AccountingSalePoster::post($purchase);

            return $purchase;
        });

        $names = $this->customerNamesByPhone($atelierId, [$phone]);

        return response([
            'message' => 'بدهی ثبت شد و از همین صفحه قابل تسویه است.',
            'purchase' => $this->formatDebtPurchase($purchase->fresh(['purchasedProducts.product']), $names[$phone] ?? ($name !== '' ? $name : null)),
        ], 201);
    }

    /**
     * گرید بدهکاران: شماره تلفن، نام، تعداد قرض، مبلغ کل بدهی.
     */
    public function grid(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);

        $baseQuery = Purchase::query()
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('is_debt_settled', false)
            ->where('total_amount', '>', 0)
            ->whereNotNull('phone')
            ->where('phone', '!=', '');

        $searchDataModel = json_decode($request->input('searchFilterModel'));
        if ($searchDataModel) {
            if (is_object($searchDataModel) && isset($searchDataModel->phone)) {
                $baseQuery->where('phone', 'like', '%'.$searchDataModel->phone.'%');
            } elseif (is_object($searchDataModel) && isset($searchDataModel->name) && trim((string) $searchDataModel->name) !== '') {
                $namePhones = $this->phonesMatchingCustomerName($atelierId, trim((string) $searchDataModel->name));
                $baseQuery->whereIn('phone', $namePhones ?: ['__none__']);
            } elseif (is_string($searchDataModel) && $searchDataModel !== '') {
                $term = $searchDataModel;
                $namePhones = $this->phonesMatchingCustomerName($atelierId, $term);
                $baseQuery->where(function ($q) use ($term, $namePhones) {
                    $q->where('phone', 'like', '%'.$term.'%');
                    if ($namePhones !== []) {
                        $q->orWhereIn('phone', $namePhones);
                    }
                });
            }
        }

        if ($request->has('phone')) {
            $baseQuery->where('phone', 'like', '%'.$request->input('phone').'%');
        }

        $purchaseIds = (clone $baseQuery)->pluck('id')->all();

        if ($purchaseIds === []) {
            return response([
                'data' => [],
                'meta' => [
                    'total_debtors' => 0,
                    'total_debt_amount' => 0,
                    'total_debt_count' => 0,
                ],
            ], 200);
        }

        $with = ['purchasedProducts'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }

        $purchases = Purchase::with($with)
            ->whereIn('id', $purchaseIds)
            ->get();

        $grouped = [];
        foreach ($purchases as $purchase) {
            $phone = $purchase->phone;
            $amount = $purchase->outstandingDebtAmount();
            if ($amount <= 0) {
                continue;
            }

            if (! isset($grouped[$phone])) {
                $grouped[$phone] = [
                    'phone' => $phone,
                    'name' => null,
                    'debt_count' => 0,
                    'total_debt_amount' => 0.0,
                ];
            }

            $grouped[$phone]['debt_count']++;
            $grouped[$phone]['total_debt_amount'] += $amount;
        }

        $names = $this->customerNamesByPhone($atelierId, array_keys($grouped));
        foreach ($grouped as $phone => &$row) {
            $row['name'] = $names[$phone] ?? null;
        }
        unset($row);

        $rows = collect($grouped)
            ->map(function (array $row) {
                $row['total_debt_amount'] = round($row['total_debt_amount'], 2);

                return $row;
            })
            ->sortByDesc('total_debt_amount')
            ->values();

        $perPage = (int) $request->input('per_page', 20);
        $perPage = $perPage > 0 ? min($perPage, 100) : 20;
        $page = max(1, (int) $request->input('page', 1));
        $total = $rows->count();
        $data = $rows->slice(($page - 1) * $perPage, $perPage)->values();

        return response([
            'data' => $data,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => (int) max(1, ceil($total / $perPage)),
            'meta' => [
                'total_debtors' => $total,
                'total_debt_amount' => round($rows->sum('total_debt_amount'), 2),
                'total_debt_count' => (int) $rows->sum('debt_count'),
            ],
        ], 200);
    }

    /**
     * لیست فاکتورهای قرضی یک مشتری (تسویه‌نشده و تسویه‌شده).
     */
    public function byPhone(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);

        if ($request->has('phone')) {
            $request->merge([
                'phone' => PhoneTools::normalizeIranPhone($request->input('phone')),
            ]);
        }

        $request->validate([
            'phone' => 'required|string|regex:/^09\d{9}$/',
            'status' => 'nullable|string|in:pending,settled,all',
        ]);

        $phone = $request->input('phone');
        $status = $request->input('status', 'all');

        $with = ['purchasedProducts.product'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }

        $query = Purchase::with($with)
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('phone', $phone)
            ->where('total_amount', '>', 0)
            ->orderByDesc('id');

        if ($status === 'pending') {
            $query->where('is_debt_settled', false);
        } elseif ($status === 'settled') {
            $query->where('is_debt_settled', true);
        }

        $names = $this->customerNamesByPhone($atelierId, [$phone]);
        $customerName = $names[$phone] ?? null;

        $purchases = $query->get()->map(fn (Purchase $p) => $this->formatDebtPurchase($p, $customerName));

        $pendingSummary = $this->pendingDebtSummaryForPhone($atelierId, $phone);

        return response([
            'phone' => $phone,
            'name' => $customerName,
            'customer_name' => $customerName,
            'debt_count' => $pendingSummary['debt_count'],
            'total_debt_amount' => $pendingSummary['total_debt_amount'],
            'purchases' => $purchases,
            'payment_batches' => $this->formatPaymentBatchesForPhone($atelierId, $phone),
        ], 200);
    }

    /**
     * جزئیات یک فاکتور قرضی.
     */
    public function show(Request $request, Purchase $purchase)
    {
        $this->assertModelBelongsToStaffAtelier($request, $purchase);

        if (! $purchase->isDebt()) {
            return response()->json(['message' => 'این فاکتور از نوع قرضی نیست.'], 422);
        }

        $with = ['purchasedProducts.product'];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }
        $purchase->load($with);

        $names = $this->customerNamesByPhone((int) $purchase->atelier_id, array_filter([$purchase->phone]));

        return response($this->formatDebtPurchase($purchase, $names[$purchase->phone] ?? null), 200);
    }

    /**
     * لیست تراکنش‌های پرداخت بدهکار (وصول نسیه، با گروه‌بندی تجمعی) و بستانکار (پرداخت به ذینفع).
     */
    public function transactions(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);

        if ($request->has('phone')) {
            $request->merge([
                'phone' => PhoneTools::normalizeIranPhone($request->input('phone')),
            ]);
        }

        $fields = $request->validate([
            'side' => 'nullable|string|in:all,debtor,creditor',
            'phone' => 'nullable|string|regex:/^09\d{9}$/',
            'from' => 'nullable|string|max:20',
            'to' => 'nullable|string|max:20',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $result = PartyPaymentTransactionService::list(
            $atelierId,
            (string) ($fields['side'] ?? 'all'),
            $fields['phone'] ?? null,
            $fields['from'] ?? null,
            $fields['to'] ?? null,
            (int) ($fields['page'] ?? 1),
            (int) ($fields['per_page'] ?? 50)
        );

        return response($result, 200);
    }

    /**
     * تسویه فاکتور قرضی — مبلغ به دریافتی‌های روز تسویه اضافه می‌شود.
     * پرداخت جزئی مجاز است تا مانده صفر شود.
     */
    public function settle(Request $request, Purchase $purchase)
    {
        $this->requireStaffShopUser($request);
        $this->assertModelBelongsToStaffAtelier($request, $purchase);

        if (! $purchase->isDebt()) {
            return response()->json(['message' => 'این فاکتور از نوع قرضی نیست.'], 422);
        }

        if ($purchase->isDebtSettled()) {
            return response()->json(['message' => 'این فاکتور قبلاً تسویه شده است.'], 422);
        }

        $payable = $purchase->outstandingDebtAmount();
        if ($payable <= 0) {
            return response()->json(['message' => 'مبلغ قابل تسویه این فاکتور صفر است.'], 422);
        }

        $fields = $request->validate([
            'card_amount' => 'nullable|numeric|min:0',
            'cash_amount' => 'nullable|numeric|min:0',
            'amount' => 'nullable|numeric|min:0',
            'payment_settlement' => 'nullable|string|in:card,cash',
            'note' => 'nullable|string|max:500',
            'shop_account_id' => 'nullable|integer|min:1',
            'settlement_batch_id' => 'nullable|string|max:36',
        ]);

        $shopAccount = null;
        if (Schema::hasColumn('purchase_debt_payments', 'shop_account_id')
            || ! Schema::hasTable('purchase_debt_payments')
        ) {
            $shopAccountId = (int) ($fields['shop_account_id'] ?? 0);
            if ($shopAccountId <= 0) {
                return response()->json(['message' => 'حساب مقصد وصول را انتخاب کنید.'], 422);
            }
            $shopAccount = ShopAccount::query()
                ->forAtelier((int) $purchase->atelier_id)
                ->active()
                ->where('id', $shopAccountId)
                ->first();
            if (! $shopAccount) {
                return response()->json(['message' => 'حساب انتخاب‌شده متعلق به این فروشگاه نیست.'], 422);
            }
        }

        $card = PriceTools::roundToman((float) ($fields['card_amount'] ?? 0));
        $cash = PriceTools::roundToman((float) ($fields['cash_amount'] ?? 0));
        $requestedAmount = isset($fields['amount']) ? PriceTools::roundToman((float) $fields['amount']) : 0.0;
        $settlement = $fields['payment_settlement'] ?? null;

        if ($card <= 0 && $cash <= 0) {
            $pay = $requestedAmount > 0 ? $requestedAmount : $payable;
            if ($settlement === 'card') {
                $card = $pay;
            } else {
                $cash = $pay;
            }
        }

        $payNow = round($card + $cash, 2);
        if ($payNow < 1) {
            return response()->json(['message' => 'مبلغ پرداخت باید حداقل ۱ تومان باشد.'], 422);
        }

        if (($payNow - $payable) > 0.02) {
            return response()->json([
                'message' => 'مبلغ پرداخت از مانده بدهی بیشتر است.',
                'payable_amount' => $payable,
                'card_amount' => $card,
                'cash_amount' => $cash,
            ], 422);
        }

        $canPartial = Schema::hasTable('purchase_debt_payments');
        if (! $canPartial && abs($payNow - $payable) > 0.02) {
            return response()->json([
                'message' => 'جمع مبلغ کارت و نقد باید برابر مبلغ بدهی باشد.',
                'payable_amount' => $payable,
                'card_amount' => $card,
                'cash_amount' => $cash,
            ], 422);
        }

        $fullySettled = false;
        $remainingAfter = $payable;

        DB::transaction(function () use ($purchase, $card, $cash, $payNow, $fields, $canPartial, $shopAccount, &$fullySettled, &$remainingAfter) {
            $locked = Purchase::query()->where('id', $purchase->id)->lockForUpdate()->first();
            if (! $locked || $locked->isDebtSettled()) {
                abort(response()->json(['message' => 'این فاکتور قبلاً تسویه شده است.'], 422));
            }

            if ($canPartial) {
                $locked->unsetRelation('debtPayments');
            }
            $remaining = $locked->outstandingDebtAmount();
            if ($remaining <= 0) {
                abort(response()->json(['message' => 'مبلغ قابل تسویه این فاکتور صفر است.'], 422));
            }
            if (($payNow - $remaining) > 0.02) {
                abort(response()->json([
                    'message' => 'مبلغ پرداخت از مانده بدهی بیشتر است.',
                    'payable_amount' => $remaining,
                ], 422));
            }

            $remainingAfter = round($remaining - $payNow, 2);
            $fullySettled = $remainingAfter <= 0.02;

            if ($canPartial) {
                $paymentFields = [
                    'purchase_id' => $locked->id,
                    'card_amount' => $card,
                    'cash_amount' => $cash,
                    'note' => $fields['note'] ?? null,
                    'paid_at' => now(),
                ];
                if ($shopAccount && Schema::hasColumn('purchase_debt_payments', 'shop_account_id')) {
                    $paymentFields['shop_account_id'] = $shopAccount->id;
                }
                $batchId = trim((string) ($fields['settlement_batch_id'] ?? ''));
                if ($batchId !== '' && Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')) {
                    $paymentFields['settlement_batch_id'] = $batchId;
                }
                $payment = PurchaseDebtPayment::create($paymentFields);

                $locked->update([
                    'is_debt_settled' => $fullySettled,
                    'debt_settled_at' => $fullySettled ? now() : $locked->debt_settled_at,
                    'debt_settled_card_amount' => round((float) $locked->debt_settled_card_amount + $card, 2),
                    'debt_settled_cash_amount' => round((float) $locked->debt_settled_cash_amount + $cash, 2),
                    'debt_settlement_note' => $fields['note'] ?? $locked->debt_settlement_note,
                ]);
                AccountingSalePoster::postDebtPayment($payment->fresh());
            } else {
                $locked->update([
                    'is_debt_settled' => true,
                    'debt_settled_at' => now(),
                    'debt_settled_card_amount' => $card,
                    'debt_settled_cash_amount' => $cash,
                    'debt_settlement_note' => $fields['note'] ?? null,
                ]);
                $fresh = $locked->fresh();
                if ($shopAccount) {
                    $fresh->settlement_shop_account_id = $shopAccount->id;
                }
                AccountingSalePoster::postDebtSettle($fresh);
                $fullySettled = true;
                $remainingAfter = 0.0;
            }
        });

        $with = ['purchasedProducts.product'];
        if ($canPartial) {
            $with[] = 'debtPayments';
        }
        $purchase->refresh()->load($with);
        $names = $this->customerNamesByPhone((int) $purchase->atelier_id, array_filter([$purchase->phone]));

        $message = $fullySettled
            ? 'فاکتور با موفقیت تسویه شد.'
            : 'پرداخت ثبت شد. مانده بدهی '.number_format($remainingAfter).' تومان است.';

        return response([
            'message' => $message,
            'remaining_amount' => round(max(0, $remainingAfter), 2),
            'is_debt_settled' => $fullySettled,
            'purchase' => $this->formatDebtPurchase($purchase, $names[$purchase->phone] ?? null),
        ], 200);
    }

    /**
     * تسویه یک یا چند فاکتور نسیه با یک چک دریافتی.
     * یک چک ۱۰ میلیونی می‌تواند چند فاکتور ۲ میلیونی را پوشش دهد.
     *
     * Body: { cheque_id, purchase_ids: number[], note? }
     * یا: { cheque_id, items: [{ purchase_id, amount? }], note? }
     */
    public function settleWithCheque(Request $request)
    {
        $this->requireStaffShopUser($request);
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'تسویه فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        if (! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'cheque_id')
        ) {
            return response()->json([
                'message' => 'برای تسویه چکی، ستون cheque_id روی purchase_debt_payments لازم است.',
            ], 422);
        }

        $fields = $request->validate([
            'cheque_id' => 'required|integer|min:1',
            'purchase_ids' => 'nullable|array|min:1|max:50',
            'purchase_ids.*' => 'integer|min:1',
            'items' => 'nullable|array|min:1|max:50',
            'items.*.purchase_id' => 'required_with:items|integer|min:1',
            'items.*.amount' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:500',
        ]);

        $requestedItems = [];
        if (! empty($fields['items']) && is_array($fields['items'])) {
            foreach ($fields['items'] as $row) {
                $id = (int) ($row['purchase_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $requestedItems[$id] = isset($row['amount'])
                    ? PriceTools::roundToman((float) $row['amount'])
                    : null;
            }
        } elseif (! empty($fields['purchase_ids']) && is_array($fields['purchase_ids'])) {
            foreach ($fields['purchase_ids'] as $id) {
                $purchaseId = (int) $id;
                if ($purchaseId > 0) {
                    $requestedItems[$purchaseId] = null;
                }
            }
        }

        if ($requestedItems === []) {
            return response()->json(['message' => 'حداقل یک فاکتور نسیه انتخاب کنید.'], 422);
        }

        $settled = [];
        $totalChequeUsed = 0.0;

        try {
            DB::transaction(function () use (
                $request,
                $atelierId,
                $fields,
                $requestedItems,
                &$settled,
                &$totalChequeUsed
            ) {
                $cheque = Cheque::query()
                    ->where('atelier_id', $atelierId)
                    ->where('id', (int) $fields['cheque_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $cheque) {
                    abort(response()->json(['message' => 'چک یافت نشد.'], 404));
                }
                if ($cheque->type !== Cheque::TYPE_RECEIVED || $cheque->status !== Cheque::STATUS_PENDING) {
                    abort(response()->json(['message' => 'فقط چک دریافتیِ در انتظار برای تسویه نسیه مجاز است.'], 422));
                }
                if ($cheque->purchase_id) {
                    abort(response()->json(['message' => 'این چک قبلاً به فروش وصل شده و برای تسویه نسیه قابل استفاده نیست.'], 422));
                }

                $cheque->load('debtPayments');
                $available = $cheque->availableForDebtAmount();
                if ($available < 0.01) {
                    abort(response()->json(['message' => 'مانده قابل تخصیص این چک صفر است.'], 422));
                }

                $hadNoDebtAllocation = $cheque->allocatedToDebtAmount() < 0.01;

                $purchases = Purchase::query()
                    ->where('atelier_id', $atelierId)
                    ->whereIn('id', array_keys($requestedItems))
                    ->where('payment_type', 'debt')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($purchases->count() !== count($requestedItems)) {
                    abort(response()->json(['message' => 'یک یا چند فاکتور نسیه معتبر نیست.'], 422));
                }

                foreach ($purchases as $purchase) {
                    $this->assertModelBelongsToStaffAtelier($request, $purchase);
                    if ($purchase->isDebtSettled()) {
                        abort(response()->json([
                            'message' => 'فاکتور #'.$purchase->id.' قبلاً تسویه شده است.',
                        ], 422));
                    }
                }

                // ترتیب پایدار: شناسه صعودی
                $orderedIds = array_keys($requestedItems);
                sort($orderedIds, SORT_NUMERIC);

                $pool = $available;
                $allocations = [];
                foreach ($orderedIds as $purchaseId) {
                    /** @var Purchase $purchase */
                    $purchase = $purchases->get($purchaseId);
                    $purchase->unsetRelation('debtPayments');
                    $remaining = $purchase->outstandingDebtAmount();
                    if ($remaining < 0.01) {
                        abort(response()->json([
                            'message' => 'مانده فاکتور #'.$purchaseId.' صفر است.',
                        ], 422));
                    }

                    $wanted = $requestedItems[$purchaseId];
                    if ($wanted === null) {
                        $wanted = $remaining;
                    }
                    $wanted = PriceTools::roundToman((float) $wanted);
                    if ($wanted < 0.01) {
                        abort(response()->json([
                            'message' => 'مبلغ تخصیص فاکتور #'.$purchaseId.' نامعتبر است.',
                        ], 422));
                    }
                    if (($wanted - $remaining) > 0.02) {
                        abort(response()->json([
                            'message' => 'مبلغ تخصیص فاکتور #'.$purchaseId.' از مانده بیشتر است.',
                            'remaining_amount' => $remaining,
                        ], 422));
                    }

                    $take = min($wanted, $pool);
                    $take = PriceTools::roundToman($take);
                    if ($take < 0.01) {
                        abort(response()->json([
                            'message' => 'مانده چک برای پوشش فاکتور #'.$purchaseId.' کافی نیست.',
                            'available_amount' => $available,
                        ], 422));
                    }
                    if (($wanted - $take) > 0.02) {
                        abort(response()->json([
                            'message' => 'مانده چک برای پوشش کامل مبلغ درخواستی کافی نیست.',
                            'available_amount' => $available,
                            'needed' => $wanted,
                        ], 422));
                    }

                    $allocations[] = [$purchase, $take, $remaining];
                    $pool = PriceTools::roundToman($pool - $take);
                }

                if ($hadNoDebtAllocation) {
                    AccountingMiscPoster::reverseReceivedCheque($cheque);
                }

                $note = $fields['note'] ?? null;
                $chequeBatchId = count($allocations) > 1
                    && Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')
                    ? (string) Str::uuid()
                    : null;
                foreach ($allocations as [$purchase, $take, $remainingBefore]) {
                    $chequePaymentFields = [
                        'purchase_id' => $purchase->id,
                        'cheque_id' => $cheque->id,
                        'card_amount' => 0,
                        'cash_amount' => 0,
                        'cheque_amount' => $take,
                        'note' => $note,
                        'paid_at' => now(),
                    ];
                    if ($chequeBatchId) {
                        $chequePaymentFields['settlement_batch_id'] = $chequeBatchId;
                    }
                    $payment = PurchaseDebtPayment::create($chequePaymentFields);

                    $remainingAfter = PriceTools::roundToman($remainingBefore - $take);
                    $fullySettled = $remainingAfter <= 0.02;

                    $purchase->update([
                        'is_debt_settled' => $fullySettled,
                        'debt_settled_at' => $fullySettled ? now() : $purchase->debt_settled_at,
                        'debt_settlement_note' => $note ?? $purchase->debt_settlement_note,
                    ]);

                    AccountingSalePoster::postDebtPayment($payment->fresh());

                    $settled[] = [
                        'purchase_id' => $purchase->id,
                        'cheque_amount' => $take,
                        'remaining_amount' => max(0, $remainingAfter),
                        'is_debt_settled' => $fullySettled,
                    ];
                    $totalChequeUsed = PriceTools::roundToman($totalChequeUsed + $take);
                }
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse();
        }

        return response([
            'message' => count($settled) > 1
                ? count($settled).' فاکتور با چک تسویه شد.'
                : 'فاکتور با چک تسویه شد.',
            'cheque_id' => (int) $fields['cheque_id'],
            'cheque_amount_used' => $totalChequeUsed,
            'settled' => $settled,
        ], 200);
    }

    /**
     * پرداخت مبلغ مشخص به بدهی یک مشتری — از فاکتورهای قدیمی‌تر به جدیدتر (FIFO).
     * Body: { phone, amount, shop_account_id, card_amount?, cash_amount?, payment_settlement?, note? }
     */
    public function settleByAmount(Request $request)
    {
        $this->requireStaffShopUser($request);
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'تسویه فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        if (! Schema::hasTable('purchase_debt_payments')) {
            return response()->json([
                'message' => 'جدول پرداخت نسیه در دسترس نیست.',
            ], 422);
        }

        if ($request->has('phone')) {
            $request->merge([
                'phone' => PhoneTools::normalizeIranPhone($request->input('phone')),
            ]);
        }

        $fields = $request->validate([
            'phone' => 'required|string|regex:/^09\d{9}$/',
            'amount' => 'nullable|numeric|min:0',
            'card_amount' => 'nullable|numeric|min:0',
            'cash_amount' => 'nullable|numeric|min:0',
            'payment_settlement' => 'nullable|string|in:card,cash',
            'note' => 'nullable|string|max:500',
            'shop_account_id' => 'nullable|integer|min:1',
            'cheque_id' => 'nullable|integer|min:1',
        ]);

        if (! empty($fields['cheque_id'])) {
            return $this->settleByAmountWithCheque($request, $atelierId, $fields);
        }

        $shopAccountId = (int) ($fields['shop_account_id'] ?? 0);
        if ($shopAccountId <= 0) {
            return response()->json(['message' => 'حساب مقصد وصول را انتخاب کنید.'], 422);
        }

        $shopAccount = ShopAccount::query()
            ->forAtelier($atelierId)
            ->active()
            ->where('id', $shopAccountId)
            ->first();
        if (! $shopAccount) {
            return response()->json(['message' => 'حساب انتخاب‌شده متعلق به این فروشگاه نیست.'], 422);
        }

        $card = PriceTools::roundToman((float) ($fields['card_amount'] ?? 0));
        $cash = PriceTools::roundToman((float) ($fields['cash_amount'] ?? 0));
        $requestedAmount = isset($fields['amount']) ? PriceTools::roundToman((float) $fields['amount']) : 0.0;
        $settlement = $fields['payment_settlement'] ?? null;

        if ($card <= 0 && $cash <= 0) {
            $pay = $requestedAmount;
            if ($pay < 1) {
                return response()->json(['message' => 'مبلغ پرداخت باید حداقل ۱ تومان باشد.'], 422);
            }
            if ($settlement === 'card') {
                $card = $pay;
            } else {
                $cash = $pay;
            }
        }

        $payNow = PriceTools::roundToman($card + $cash);
        if ($payNow < 1) {
            return response()->json(['message' => 'مبلغ پرداخت باید حداقل ۱ تومان باشد.'], 422);
        }

        $phone = (string) $fields['phone'];
        $settled = [];
        $hasBatchColumn = Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id');
        $batchId = $hasBatchColumn ? (string) Str::uuid() : null;
        $paidAt = now();
        $totalApplied = 0.0;

        try {
            DB::transaction(function () use (
                $request,
                $atelierId,
                $phone,
                $card,
                $cash,
                $payNow,
                $fields,
                $shopAccount,
                $hasBatchColumn,
                $batchId,
                $paidAt,
                &$settled,
                &$totalApplied
            ) {
                $purchases = Purchase::query()
                    ->where('atelier_id', $atelierId)
                    ->where('payment_type', 'debt')
                    ->where('phone', $phone)
                    ->where('is_debt_settled', false)
                    ->where('total_amount', '>', 0)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($purchases->isEmpty()) {
                    abort(response()->json(['message' => 'فاکتور نسیهٔ باز برای این مشتری یافت نشد.'], 422));
                }

                foreach ($purchases as $purchase) {
                    $this->assertModelBelongsToStaffAtelier($request, $purchase);
                }

                $remainings = [];
                $totalRemaining = 0.0;
                foreach ($purchases as $purchase) {
                    $purchase->unsetRelation('debtPayments');
                    $remaining = $purchase->outstandingDebtAmount();
                    if ($remaining < 0.01) {
                        continue;
                    }
                    $remainings[] = [$purchase, $remaining];
                    $totalRemaining = PriceTools::roundToman($totalRemaining + $remaining);
                }

                if ($remainings === []) {
                    abort(response()->json(['message' => 'مانده بدهی این مشتری صفر است.'], 422));
                }

                if (($payNow - $totalRemaining) > 0.02) {
                    abort(response()->json([
                        'message' => 'مبلغ پرداخت از جمع مانده بدهی بیشتر است.',
                        'payable_amount' => $totalRemaining,
                    ], 422));
                }

                $pool = $payNow;
                $cardPool = $card;
                $cashPool = $cash;
                $note = $fields['note'] ?? null;
                $hasAccountColumn = Schema::hasColumn('purchase_debt_payments', 'shop_account_id');

                foreach ($remainings as $index => [$purchase, $remaining]) {
                    if ($pool < 0.01) {
                        break;
                    }

                    $take = PriceTools::roundToman(min($remaining, $pool));
                    if ($take < 0.01) {
                        break;
                    }

                    $isLast = ($index === count($remainings) - 1) || ($pool - $take) < 0.01;
                    if ($isLast || $take >= $pool - 0.02) {
                        $takeCard = PriceTools::roundToman(min($cardPool, $take));
                        $takeCash = PriceTools::roundToman($take - $takeCard);
                        if (($takeCash - $cashPool) > 0.02) {
                            $takeCash = $cashPool;
                            $takeCard = PriceTools::roundToman($take - $takeCash);
                        }
                    } else {
                        $takeCard = $payNow > 0
                            ? PriceTools::roundToman(min($cardPool, min($take, ($card * $take) / $payNow)))
                            : 0.0;
                        $takeCash = PriceTools::roundToman($take - $takeCard);
                        if (($takeCash - $cashPool) > 0.02) {
                            $takeCash = $cashPool;
                            $takeCard = PriceTools::roundToman($take - $takeCash);
                        }
                    }

                    $paymentFields = [
                        'purchase_id' => $purchase->id,
                        'card_amount' => $takeCard,
                        'cash_amount' => $takeCash,
                        'note' => $note,
                        'paid_at' => $paidAt,
                    ];
                    if ($hasAccountColumn) {
                        $paymentFields['shop_account_id'] = $shopAccount->id;
                    }
                    if ($hasBatchColumn && $batchId) {
                        $paymentFields['settlement_batch_id'] = $batchId;
                    }

                    $payment = PurchaseDebtPayment::create($paymentFields);

                    $remainingAfter = PriceTools::roundToman($remaining - $take);
                    $fullySettled = $remainingAfter <= 0.02;

                    $purchase->update([
                        'is_debt_settled' => $fullySettled,
                        'debt_settled_at' => $fullySettled ? $paidAt : $purchase->debt_settled_at,
                        'debt_settled_card_amount' => round((float) $purchase->debt_settled_card_amount + $takeCard, 2),
                        'debt_settled_cash_amount' => round((float) $purchase->debt_settled_cash_amount + $takeCash, 2),
                        'debt_settlement_note' => $note ?? $purchase->debt_settlement_note,
                    ]);

                    AccountingSalePoster::postDebtPayment($payment->fresh());

                    $settled[] = [
                        'purchase_id' => $purchase->id,
                        'amount' => $take,
                        'card_amount' => $takeCard,
                        'cash_amount' => $takeCash,
                        'remaining_amount' => max(0, $remainingAfter),
                        'is_debt_settled' => $fullySettled,
                    ];

                    $totalApplied = PriceTools::roundToman($totalApplied + $take);
                    $pool = PriceTools::roundToman($pool - $take);
                    $cardPool = PriceTools::roundToman($cardPool - $takeCard);
                    $cashPool = PriceTools::roundToman($cashPool - $takeCash);
                }

                if ($settled === []) {
                    abort(response()->json(['message' => 'هیچ مبلغی اعمال نشد.'], 422));
                }
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse();
        }

        $invoiceCount = count($settled);
        $message = $invoiceCount > 1
            ? number_format($totalApplied).' تومان روی '.$invoiceCount.' فاکتور (از قدیمی‌تر) ثبت شد.'
            : number_format($totalApplied).' تومان روی ۱ فاکتور ثبت شد.';

        return response([
            'message' => $message,
            'settlement_batch_id' => $batchId,
            'amount_applied' => $totalApplied,
            'invoice_count' => $invoiceCount,
            'settled' => $settled,
            'payment_batches' => $batchId
                ? $this->formatPaymentBatchesForPhone($atelierId, $phone)
                : [],
        ], 200);
    }

    /**
     * پرداخت مبلغ با چک روی بدهی یک مشتری — FIFO از قدیمی‌تر.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function settleByAmountWithCheque(Request $request, int $atelierId, array $fields)
    {
        if (! Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
            return response()->json([
                'message' => 'برای تسویه چکی، ستون cheque_id روی purchase_debt_payments لازم است.',
            ], 422);
        }

        $phone = (string) $fields['phone'];
        $requestedAmount = isset($fields['amount']) ? PriceTools::roundToman((float) $fields['amount']) : 0.0;
        $settled = [];
        $hasBatchColumn = Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id');
        $batchId = $hasBatchColumn ? (string) Str::uuid() : null;
        $paidAt = now();
        $totalApplied = 0.0;
        $chequeId = (int) $fields['cheque_id'];

        try {
            DB::transaction(function () use (
                $request,
                $atelierId,
                $phone,
                $requestedAmount,
                $fields,
                $chequeId,
                $hasBatchColumn,
                $batchId,
                $paidAt,
                &$settled,
                &$totalApplied
            ) {
                $cheque = Cheque::query()
                    ->where('atelier_id', $atelierId)
                    ->where('id', $chequeId)
                    ->lockForUpdate()
                    ->first();

                if (! $cheque) {
                    abort(response()->json(['message' => 'چک یافت نشد.'], 404));
                }
                if ($cheque->type !== Cheque::TYPE_RECEIVED || $cheque->status !== Cheque::STATUS_PENDING) {
                    abort(response()->json(['message' => 'فقط چک دریافتیِ در انتظار برای تسویه نسیه مجاز است.'], 422));
                }
                if ($cheque->purchase_id) {
                    abort(response()->json(['message' => 'این چک قبلاً به فروش وصل شده و برای تسویه نسیه قابل استفاده نیست.'], 422));
                }

                $cheque->load('debtPayments');
                $available = $cheque->availableForDebtAmount();
                if ($available < 0.01) {
                    abort(response()->json(['message' => 'مانده قابل تخصیص این چک صفر است.'], 422));
                }

                $hadNoDebtAllocation = $cheque->allocatedToDebtAmount() < 0.01;

                $purchases = Purchase::query()
                    ->where('atelier_id', $atelierId)
                    ->where('payment_type', 'debt')
                    ->where('phone', $phone)
                    ->where('is_debt_settled', false)
                    ->where('total_amount', '>', 0)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($purchases->isEmpty()) {
                    abort(response()->json(['message' => 'فاکتور نسیهٔ باز برای این مشتری یافت نشد.'], 422));
                }

                foreach ($purchases as $purchase) {
                    $this->assertModelBelongsToStaffAtelier($request, $purchase);
                }

                $remainings = [];
                $totalRemaining = 0.0;
                foreach ($purchases as $purchase) {
                    $purchase->unsetRelation('debtPayments');
                    $remaining = $purchase->outstandingDebtAmount();
                    if ($remaining < 0.01) {
                        continue;
                    }
                    $remainings[] = [$purchase, $remaining];
                    $totalRemaining = PriceTools::roundToman($totalRemaining + $remaining);
                }

                if ($remainings === []) {
                    abort(response()->json(['message' => 'مانده بدهی این مشتری صفر است.'], 422));
                }

                $payNow = $requestedAmount > 0 ? $requestedAmount : min($available, $totalRemaining);
                $payNow = PriceTools::roundToman(min($payNow, $available, $totalRemaining));
                if ($payNow < 1) {
                    abort(response()->json(['message' => 'مبلغ پرداخت باید حداقل ۱ تومان باشد.'], 422));
                }
                if (($requestedAmount > 0) && (($requestedAmount - $available) > 0.02)) {
                    abort(response()->json([
                        'message' => 'مبلغ پرداخت از مانده قابل تخصیص چک بیشتر است.',
                        'available_amount' => $available,
                    ], 422));
                }
                if (($requestedAmount > 0) && (($requestedAmount - $totalRemaining) > 0.02)) {
                    abort(response()->json([
                        'message' => 'مبلغ پرداخت از جمع مانده بدهی بیشتر است.',
                        'payable_amount' => $totalRemaining,
                    ], 422));
                }

                if ($hadNoDebtAllocation) {
                    AccountingMiscPoster::reverseReceivedCheque($cheque);
                }

                $pool = $payNow;
                $note = $fields['note'] ?? null;

                foreach ($remainings as [$purchase, $remaining]) {
                    if ($pool < 0.01) {
                        break;
                    }

                    $take = PriceTools::roundToman(min($remaining, $pool));
                    if ($take < 0.01) {
                        break;
                    }

                    $paymentFields = [
                        'purchase_id' => $purchase->id,
                        'cheque_id' => $cheque->id,
                        'card_amount' => 0,
                        'cash_amount' => 0,
                        'cheque_amount' => $take,
                        'note' => $note,
                        'paid_at' => $paidAt,
                    ];
                    if ($hasBatchColumn && $batchId) {
                        $paymentFields['settlement_batch_id'] = $batchId;
                    }

                    $payment = PurchaseDebtPayment::create($paymentFields);

                    $remainingAfter = PriceTools::roundToman($remaining - $take);
                    $fullySettled = $remainingAfter <= 0.02;

                    $purchase->update([
                        'is_debt_settled' => $fullySettled,
                        'debt_settled_at' => $fullySettled ? $paidAt : $purchase->debt_settled_at,
                        'debt_settlement_note' => $note ?? $purchase->debt_settlement_note,
                    ]);

                    AccountingSalePoster::postDebtPayment($payment->fresh());

                    $settled[] = [
                        'purchase_id' => $purchase->id,
                        'amount' => $take,
                        'cheque_amount' => $take,
                        'remaining_amount' => max(0, $remainingAfter),
                        'is_debt_settled' => $fullySettled,
                    ];

                    $totalApplied = PriceTools::roundToman($totalApplied + $take);
                    $pool = PriceTools::roundToman($pool - $take);
                }

                if ($settled === []) {
                    abort(response()->json(['message' => 'هیچ مبلغی اعمال نشد.'], 422));
                }
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse();
        }

        $invoiceCount = count($settled);
        $message = $invoiceCount > 1
            ? number_format($totalApplied).' تومان با چک روی '.$invoiceCount.' فاکتور (از قدیمی‌تر) ثبت شد.'
            : number_format($totalApplied).' تومان با چک روی ۱ فاکتور ثبت شد.';

        return response([
            'message' => $message,
            'settlement_batch_id' => $batchId,
            'amount_applied' => $totalApplied,
            'invoice_count' => $invoiceCount,
            'cheque_id' => $chequeId,
            'settled' => $settled,
            'payment_batches' => $batchId
                ? $this->formatPaymentBatchesForPhone($atelierId, $phone)
                : [],
        ], 200);
    }

    /**
     * حذف بدهی دستیِ اشتباه — فقط وقتی هنوز هیچ پرداختی رویش ثبت نشده؛ سند حسابداری‌اش برگشت می‌خورد.
     */
    public function destroy(Request $request, Purchase $purchase)
    {
        $this->requireStaffShopUser($request);
        $this->assertModelBelongsToStaffAtelier($request, $purchase);

        if (! $purchase->isDebt() || ! $this->isManualDebtPurchase($purchase)) {
            return response()->json(['message' => 'فقط بدهی‌های دستی از این صفحه قابل حذف هستند.'], 422);
        }

        try {
            DB::transaction(function () use ($purchase) {
                $locked = Purchase::query()->where('id', $purchase->id)->lockForUpdate()->first();
                if (! $locked) {
                    abort(response()->json(['message' => 'این بدهی قبلاً حذف شده است.'], 404));
                }
                if (Schema::hasTable('purchase_debt_payments')) {
                    $locked->load('debtPayments');
                }
                if ($locked->isDebtSettled() || $locked->recordedDebtPaymentsAmount() > 0.02) {
                    abort(response()->json([
                        'message' => 'روی این بدهی پرداخت ثبت شده و قابل حذف نیست.',
                    ], 422));
                }

                AccountingSalePoster::reversePurchase($locked);
                PurchasedProduct::query()->where('purchase_id', $locked->id)->delete();
                $locked->delete();
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse();
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response(['message' => 'بدهی دستی حذف شد.'], 200);
    }

    /**
     * بدهی ثبت‌شده با store(): یک ردیف بدون کالا، تعداد ۱ و بدون بهای تمام‌شده.
     */
    protected function isManualDebtPurchase(Purchase $purchase): bool
    {
        if ($purchase->cart_id || $purchase->oil_visit_id || $purchase->shop_table_id || $purchase->cheque_id) {
            return false;
        }
        if ((float) $purchase->discount_amount > 0.01 || (float) $purchase->credit_used > 0.01) {
            return false;
        }

        $purchase->loadMissing('purchasedProducts');
        if ($purchase->purchasedProducts->count() !== 1) {
            return false;
        }

        $line = $purchase->purchasedProducts->first();

        return ! $line->product_id
            && ! $line->produced_good_id
            && ! $line->raw_material_id
            && abs((float) $line->quantity - 1) < 0.001
            && abs((float) $line->purchase_price) < 0.01;
    }

    protected function formatDebtPurchase(Purchase $purchase, ?string $customerName = null): array
    {
        $purchase->loadMissing('purchasedProducts.product');
        if (Schema::hasTable('purchase_debt_payments')) {
            $purchase->loadMissing('debtPayments');
        }

        $paidAmount = $purchase->recordedDebtPaymentsAmount();
        $remaining = $purchase->outstandingDebtAmount();
        $isManual = $this->isManualDebtPurchase($purchase);

        return [
            'id' => $purchase->id,
            'is_manual' => $isManual,
            'can_delete' => $isManual && ! $purchase->is_debt_settled && $paidAmount <= 0.02,
            'phone' => $purchase->phone,
            'name' => $customerName,
            'customer_name' => $customerName,
            'payment_type' => $purchase->payment_type,
            'payment_type_label' => 'قرضی',
            'total_amount' => (float) $purchase->total_amount,
            'discount_amount' => (float) $purchase->discount_amount,
            'credit_used' => (float) $purchase->credit_used,
            'payable_amount' => $remaining,
            'invoice_payable_amount' => $purchase->payableAmount(),
            'paid_amount' => $paidAmount,
            'remaining_amount' => $remaining,
            'cash_amount' => (float) $purchase->cash_amount,
            'card_amount' => (float) $purchase->card_amount,
            'is_debt_settled' => (bool) $purchase->is_debt_settled,
            'debt_settled_at' => $purchase->debt_settled_at,
            'debt_settled_card_amount' => (float) $purchase->debt_settled_card_amount,
            'debt_settled_cash_amount' => (float) $purchase->debt_settled_cash_amount,
            'debt_settlement_note' => $purchase->debt_settlement_note,
            'created_at' => $purchase->created_at,
            'debt_payments' => $this->formatDebtPayments($purchase),
            'products' => $purchase->purchasedProducts->map(function ($item) {
                $product = $item->product;

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $product ? $product->name : ($item->item_name ?: null),
                    'quantity' => (float) $item->quantity,
                    'unit_type' => $product?->unit_type ?? Product::UNIT_PIECE,
                    'unit_label' => ProductQuantityTools::unitLabel($product?->unit_type),
                    'sale_price' => (float) $item->sale_price,
                    'purchase_price' => (float) $item->purchase_price,
                    'line_total' => round((float) $item->sale_price * (float) $item->quantity, 2),
                    'size' => $item->size,
                    'color' => $item->color,
                ];
            })->values(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function formatDebtPayments(Purchase $purchase): array
    {
        if (! Schema::hasTable('purchase_debt_payments')) {
            return [];
        }

        if (Schema::hasColumn('purchase_debt_payments', 'shop_account_id')) {
            $purchase->loadMissing('debtPayments.shopAccount');
        } else {
            $purchase->loadMissing('debtPayments');
        }
        if (Schema::hasColumn('purchase_debt_payments', 'cheque_id')) {
            $purchase->loadMissing('debtPayments.cheque');
        }

        return $purchase->debtPayments->map(function (PurchaseDebtPayment $payment) {
            $account = $payment->relationLoaded('shopAccount') ? $payment->shopAccount : null;
            $cheque = $payment->relationLoaded('cheque') ? $payment->cheque : null;
            $chequeAmount = (float) ($payment->cheque_amount ?? 0);
            $payrollDeductionAmount = (float) ($payment->payroll_deduction_amount ?? 0);

            return [
                'id' => $payment->id,
                'card_amount' => (float) $payment->card_amount,
                'cash_amount' => (float) $payment->cash_amount,
                'cheque_amount' => $chequeAmount,
                'payroll_deduction_amount' => $payrollDeductionAmount,
                'employee_payroll_item_id' => Schema::hasColumn('purchase_debt_payments', 'employee_payroll_item_id')
                    ? ($payment->employee_payroll_item_id ? (int) $payment->employee_payroll_item_id : null)
                    : null,
                'cheque_id' => $cheque ? (int) $cheque->id : (
                    Schema::hasColumn('purchase_debt_payments', 'cheque_id')
                        ? ($payment->cheque_id ? (int) $payment->cheque_id : null)
                        : null
                ),
                'cheque_number' => $cheque ? (string) $cheque->cheque_number : null,
                'amount' => (float) $payment->amount,
                'note' => $payment->note,
                'settlement_batch_id' => Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')
                    ? ($payment->settlement_batch_id ? (string) $payment->settlement_batch_id : null)
                    : null,
                'paid_at' => $payment->paid_at_jalali,
                'shop_account_id' => $account ? (int) $account->id : null,
                'shop_account_name' => $account ? (string) $account->name : null,
            ];
        })->values()->all();
    }

    /**
     * @return array{debt_count: int, total_debt_amount: float}
     */
    protected function pendingDebtSummaryForPhone(int $atelierId, string $phone): array
    {
        $with = [];
        if (Schema::hasTable('purchase_debt_payments')) {
            $with[] = 'debtPayments';
        }

        $pendingPurchases = Purchase::with($with)
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('phone', $phone)
            ->where('is_debt_settled', false)
            ->where('total_amount', '>', 0)
            ->get();

        $total = 0.0;
        $count = 0;
        foreach ($pendingPurchases as $purchase) {
            $amount = $purchase->outstandingDebtAmount();
            if ($amount <= 0) {
                continue;
            }
            $count++;
            $total += $amount;
        }

        return [
            'debt_count' => $count,
            'total_debt_amount' => round($total, 2),
        ];
    }

    /**
     * سندهای پرداخت تجمعی یک مشتری (چند فاکتور با یک مبلغ).
     *
     * @return list<array<string, mixed>>
     */
    protected function formatPaymentBatchesForPhone(int $atelierId, string $phone): array
    {
        if (
            ! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'settlement_batch_id')
        ) {
            return [];
        }

        $purchaseIds = Purchase::query()
            ->forAtelier($atelierId)
            ->where('payment_type', 'debt')
            ->where('phone', $phone)
            ->pluck('id')
            ->all();

        if ($purchaseIds === []) {
            return [];
        }

        $with = [];
        if (Schema::hasColumn('purchase_debt_payments', 'shop_account_id')) {
            $with[] = 'shopAccount';
        }

        $payments = PurchaseDebtPayment::query()
            ->when($with !== [], fn ($q) => $q->with($with))
            ->whereIn('purchase_id', $purchaseIds)
            ->whereNotNull('settlement_batch_id')
            ->where('settlement_batch_id', '!=', '')
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get();

        if ($payments->isEmpty()) {
            return [];
        }

        $grouped = [];
        foreach ($payments as $payment) {
            $batchId = (string) $payment->settlement_batch_id;
            if (! isset($grouped[$batchId])) {
                $account = $payment->relationLoaded('shopAccount') ? $payment->shopAccount : null;
                $grouped[$batchId] = [
                    'settlement_batch_id' => $batchId,
                    'paid_at' => $payment->paid_at_jalali,
                    'card_amount' => 0.0,
                    'cash_amount' => 0.0,
                    'cheque_amount' => 0.0,
                    'payroll_deduction_amount' => 0.0,
                    'amount' => 0.0,
                    'note' => $payment->note,
                    'shop_account_id' => $account ? (int) $account->id : null,
                    'shop_account_name' => $account ? (string) $account->name : null,
                    'purchase_ids' => [],
                    'invoice_count' => 0,
                ];
            }

            $grouped[$batchId]['card_amount'] = round(
                $grouped[$batchId]['card_amount'] + (float) $payment->card_amount,
                2
            );
            $grouped[$batchId]['cash_amount'] = round(
                $grouped[$batchId]['cash_amount'] + (float) $payment->cash_amount,
                2
            );
            $grouped[$batchId]['cheque_amount'] = round(
                $grouped[$batchId]['cheque_amount'] + (float) ($payment->cheque_amount ?? 0),
                2
            );
            $grouped[$batchId]['payroll_deduction_amount'] = round(
                $grouped[$batchId]['payroll_deduction_amount'] + (float) ($payment->payroll_deduction_amount ?? 0),
                2
            );
            $grouped[$batchId]['amount'] = round(
                $grouped[$batchId]['amount'] + (float) $payment->amount,
                2
            );
            $purchaseId = (int) $payment->purchase_id;
            if (! in_array($purchaseId, $grouped[$batchId]['purchase_ids'], true)) {
                $grouped[$batchId]['purchase_ids'][] = $purchaseId;
            }
        }

        foreach ($grouped as &$batch) {
            $batch['invoice_count'] = count($batch['purchase_ids']);
        }
        unset($batch);

        return array_values($grouped);
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, string>
     */
    protected function customerNamesByPhone(int $atelierId, array $phones): array
    {
        $phones = array_values(array_unique(array_filter($phones, fn ($p) => is_string($p) && $p !== '')));
        if ($phones === [] || ! Schema::hasTable('user_shiksho') || ! Schema::hasColumn('user_shiksho', 'name')) {
            return [];
        }

        return UserShiksho::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('phone', $phones)
            ->whereNotNull('name')
            ->where('name', '!=', '')
            ->pluck('name', 'phone')
            ->all();
    }

    /**
     * @return list<string>
     */
    protected function phonesMatchingCustomerName(int $atelierId, string $name): array
    {
        if ($name === '' || ! Schema::hasTable('user_shiksho') || ! Schema::hasColumn('user_shiksho', 'name')) {
            return [];
        }

        return UserShiksho::query()
            ->where('atelier_id', $atelierId)
            ->where('name', 'like', '%'.$name.'%')
            ->pluck('phone')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
