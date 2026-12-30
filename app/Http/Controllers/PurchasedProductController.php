<?php

namespace App\Http\Controllers;

use App\Models\PurchasedProduct;
use App\Models\Purchase;
use App\Models\Product;
use App\Models\Installment;
use App\Models\Cheque;
use App\Models\PurchaseDebtPayment;
use App\Models\UserShiksho;
use App\Models\CustomerPhone;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Services\AccountingSalePoster;
use App\Services\PurchaseHistoryEnricher;
use App\Services\PurchaseItemReturnService;
use App\Services\PurchaseReplaceService;
use App\Services\ShopPosSaleService;
use App\Tools\PriceTools;
use App\Tools\PhoneTools;
use App\Tools\ProductQuantityTools;
use App\Tools\SmsTools;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Morilog\Jalali\Jalalian;


class PurchasedProductController extends Controller
{
    public function index(Request $request)
{
    $atelierId = $this->shopAtelierIdOrAbort($request);
    \App\Models\Setting::setShopContext($atelierId);

    // فقط Purchase هایی که:
    // 1. cart_id ندارند (فروش فیزیکی مستقیم)
    // 2. یا cart_id دارند و Cart status آن‌ها shipped است
    // 3. مبلغ > 0، یا برگشت دارد، یا هنوز ردیف کالا دارد (فروش صفرشدهٔ باگ‌دار هم دیده شود)
    $query = Purchase::with([
            'purchasedProducts.product',
            'purchasedProducts.producedGood',
            'purchasedProducts.rawMaterial',
            'installments',
            'cheque',
            'receivedCheques',
        ]);
    $hasReturnTable = Schema::hasTable('purchase_item_returns');
    if ($hasReturnTable) {
        $query->withCount('itemReturns');
        $query->withSum('itemReturns as returned_sale_total', 'return_sale_total');
        $query->with('itemReturns');
    }
    $query->where('atelier_id', $atelierId)
        ->where(function ($amountQuery) use ($hasReturnTable) {
            $amountQuery->where('total_amount', '>', 0)
                ->orWhereHas('purchasedProducts');
            if ($hasReturnTable) {
                $amountQuery->orWhereHas('itemReturns');
            }
        })
        ->where(function($q) {
            $q->whereNull('cart_id') // فروش فیزیکی
              ->orWhereHas('cart', function($cartQuery) {
                  $cartQuery->where('status', Cart::STATUS_SHIPPED); // سفارش اینترنتی که shipped شده
              });
        })
        ->orderBy('id', 'desc');

    // جستجو بر اساس searchFilterModel (تلفن، نام، شماره فاکتور/id، فیش روزانه)
    $searchDataModel = json_decode($request->input('searchFilterModel'));
    if ($searchDataModel) {
        $query->where(function ($q) use ($searchDataModel, $atelierId) {
            $applyInvoiceOrTicket = function ($builder, string $raw) {
                $normalized = strtr($raw, [
                    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                    '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                    '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                ]);
                $digits = preg_replace('/\D+/', '', $normalized) ?? '';
                if ($digits === '') {
                    return;
                }
                $num = (int) $digits;
                if ($num <= 0) {
                    return;
                }
                $builder->orWhere('id', $num);
                if (Schema::hasColumn('purchases', 'daily_ticket_number')) {
                    $builder->orWhere('daily_ticket_number', $num);
                }
            };

            if (is_object($searchDataModel)) {
                $hasClause = false;
                if (isset($searchDataModel->phone) && trim((string) $searchDataModel->phone) !== '') {
                    $q->where('phone', 'like', '%'.trim((string) $searchDataModel->phone).'%');
                    $hasClause = true;
                }
                if (isset($searchDataModel->customer_name)
                    && Schema::hasTable('user_shiksho')
                    && Schema::hasColumn('user_shiksho', 'name')
                ) {
                    $name = trim((string) $searchDataModel->customer_name);
                    if ($name !== '') {
                        $q->orWhereIn('phone', function ($sub) use ($atelierId, $name) {
                            $sub->select('phone')
                                ->from('user_shiksho')
                                ->where('atelier_id', $atelierId)
                                ->where('name', 'like', '%'.$name.'%');
                        });
                        $hasClause = true;
                    }
                }
                if (isset($searchDataModel->id) && trim((string) $searchDataModel->id) !== '') {
                    $applyInvoiceOrTicket($q, (string) $searchDataModel->id);
                    $hasClause = true;
                }
                if (isset($searchDataModel->daily_ticket_number)
                    && trim((string) $searchDataModel->daily_ticket_number) !== ''
                ) {
                    $applyInvoiceOrTicket($q, (string) $searchDataModel->daily_ticket_number);
                    $hasClause = true;
                }
                // اگر فقط تلفن/نام پر شده (جستجوی عمومی Grid)، شماره فاکتور/فیش را هم OR کن
                $freeTerm = trim((string) (
                    $searchDataModel->phone
                    ?? $searchDataModel->customer_name
                    ?? $searchDataModel->id
                    ?? $searchDataModel->daily_ticket_number
                    ?? ''
                ));
                if ($freeTerm !== '' && $hasClause) {
                    $applyInvoiceOrTicket($q, $freeTerm);
                }
            } elseif (is_string($searchDataModel)) {
                $term = trim($searchDataModel);
                if ($term !== '') {
                    $q->where('phone', 'like', '%'.$term.'%');
                    if (Schema::hasTable('user_shiksho') && Schema::hasColumn('user_shiksho', 'name')) {
                        $q->orWhereIn('phone', function ($sub) use ($atelierId, $term) {
                            $sub->select('phone')
                                ->from('user_shiksho')
                                ->where('atelier_id', $atelierId)
                                ->where('name', 'like', '%'.$term.'%');
                        });
                    }
                    $applyInvoiceOrTicket($q, $term);
                }
            }
        });
    }

    // فیلتر تاریخ
    if ($request->has('filter')) {
        if ($request->filter === 'today') {
            $query->whereDate('created_at', Carbon::today());
        } elseif ($request->filter === 'week') {
            // فیلتر هفته شمسی (شنبه تا جمعه)
            $now = Jalalian::now();
            $dayOfWeek = $now->getDayOfWeek(); // 0 = شنبه, 6 = جمعه
            $startOfWeek = Jalalian::now()->subDays($dayOfWeek)->toCarbon()->startOfDay();
            $endOfWeek = Jalalian::now()->addDays(6 - $dayOfWeek)->toCarbon()->endOfDay();
            $query->whereBetween('created_at', [$startOfWeek, $endOfWeek]);
        } elseif ($request->filter === 'month') {
            $query->whereMonth('created_at', Carbon::now()->month)
                  ->whereYear('created_at', Carbon::now()->year);
        } elseif ($request->filter === 'range') {
            // فیلتر بازه تاریخ شمسی
            if ($request->has('from_date')) {
                $fromDate = json_decode($request->input('from_date'));
                $fromCarbon = (new Jalalian($fromDate->year, $fromDate->month, $fromDate->day))->toCarbon()->startOfDay();
                $query->where('created_at', '>=', $fromCarbon);
            }
            if ($request->has('to_date')) {
                $toDate = json_decode($request->input('to_date'));
                $toCarbon = (new Jalalian($toDate->year, $toDate->month, $toDate->day))->toCarbon()->endOfDay();
                $query->where('created_at', '<=', $toCarbon);
            }
        }
    }

    $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
    $items = $query->paginate($perPage);

    // محاسبه مجموع مبلغ واقعی پرداخت شده برای آیتم‌های این صفحه
    $total = 0;
    foreach ($items->items() as $purchase) {
        // برای خریدهای اقساطی: مجموع قسط‌های پرداخت شده
        // برای خریدهای نقدی: مبلغ کل خرید
        if ($purchase->isInstallment()) {
            $total += $purchase->paid_amount;
        } elseif ($purchase->isDebt()) {
            $total += $purchase->isDebtSettled()
                ? $purchase->payableAmount()
                : $purchase->immediatePaidAmount();
        } elseif ($purchase->isCheque()) {
            $total += $purchase->immediatePaidAmount()
                + ($purchase->isChequeSettled() ? $purchase->chequeAmount() : 0);
        } else {
            $total += $purchase->total_amount;
        }
    }

    // اضافه کردن به meta به شکل درست
    $items->withPath(url()->current()); // حفظ مسیر URL

    // تبدیل به array و اضافه کردن فیلد paid_amount برای خریدهای اقساطی
    $itemsArray = $items->toArray();

    $customerNames = [];
    if (Schema::hasTable('user_shiksho') && Schema::hasColumn('user_shiksho', 'name')) {
        $phones = collect($itemsArray['data'] ?? [])
            ->pluck('phone')
            ->filter(fn ($p) => is_string($p) && $p !== '')
            ->unique()
            ->values()
            ->all();
        if ($phones !== []) {
            $customerNames = UserShiksho::query()
                ->where('atelier_id', $atelierId)
                ->whereIn('phone', $phones)
                ->whereNotNull('name')
                ->where('name', '!=', '')
                ->pluck('name', 'phone')
                ->all();
        }
    }

    $latestReturnsByPurchase = [];
    $returnsByPurchase = collect();
    if ($hasReturnTable) {
        $purchaseIds = collect($itemsArray['data'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        if ($purchaseIds !== []) {
            try {
                $allReturns = \App\Models\PurchaseItemReturn::query()
                    ->whereIn('purchase_id', $purchaseIds)
                    ->orderByDesc('id')
                    ->with(PurchaseHistoryEnricher::returnItemRelations())
                    ->get();
            } catch (\Throwable $e) {
                report($e);
                $allReturns = \App\Models\PurchaseItemReturn::query()
                    ->whereIn('purchase_id', $purchaseIds)
                    ->orderByDesc('id')
                    ->get(['id', 'purchase_id', 'user_name', 'notes', 'return_sale_total', 'created_at']);
            }
            $returnsByPurchase = $allReturns->groupBy(fn ($row) => (int) $row->purchase_id);
            $latestReturnsByPurchase = $returnsByPurchase
                ->map(fn ($rows) => $rows->first())
                ->all();
        }
    }

    $sellerNamesByUserId = [];
    $missingSellerUserIds = collect($itemsArray['data'] ?? [])
        ->filter(function ($row) {
            $name = trim((string) ($row['sold_by_name'] ?? ''));

            return ($name === '' || $name === '—') && (int) ($row['sold_by_user_id'] ?? 0) > 0;
        })
        ->pluck('sold_by_user_id')
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->all();
    if ($missingSellerUserIds !== []) {
        $sellerNamesByUserId = \App\Models\User::query()
            ->with('shopEmployee')
            ->whereIn('id', $missingSellerUserIds)
            ->get()
            ->mapWithKeys(fn (\App\Models\User $u) => [$u->id => $u->shopDisplayName()])
            ->all();
    }

    foreach ($itemsArray['data'] as &$purchaseData) {
        $purchase = $items->firstWhere('id', $purchaseData['id']);
        if ($purchase && $purchase->isInstallment()) {
            // اضافه کردن فیلد paid_amount برای خریدهای اقساطی
            $purchaseData['paid_amount'] = (float) $purchase->paid_amount;
        }
        if ($purchase && $purchase->isDebt()) {
            $purchaseData['payable_amount'] = $purchase->payableAmount();
            $purchaseData['is_debt_settled'] = (bool) $purchase->is_debt_settled;
            $purchaseData['payment_type_label'] = 'قرضی';
            [$refundCash, $refundCard] = PurchaseItemReturnService::refundableCashCard($purchase);
            $purchaseData['refundable_cash_amount'] = $refundCash;
            $purchaseData['refundable_card_amount'] = $refundCard;
        }
        if ($purchase && $purchase->isCheque()) {
            $purchaseData['payable_amount'] = $purchase->payableAmount();
            $purchaseData['is_cheque_settled'] = $purchase->isChequeSettled();
            $purchaseData['outstanding_cheque_amount'] = $purchase->outstandingChequeAmount();
            $purchaseData['cheque_amount'] = $purchase->chequeAmount();
            $purchaseData['immediate_paid_amount'] = $purchase->immediatePaidAmount();
            $purchaseData['payment_type_label'] = $purchase->immediatePaidAmount() > 0.02
                ? 'نقد/کارت + چک'
                : 'چکی';
            $purchaseData['cheque_id'] = $purchase->cheque_id;
            $purchaseData['received_cheques'] = $purchase->saleChequeRows()->values()->all();
        }
        $purchaseData['daily_ticket_number'] = $purchase?->daily_ticket_number;
        $purchaseData['dailyTicketNumber'] = $purchase?->daily_ticket_number;

        $phone = is_string($purchaseData['phone'] ?? null) ? $purchaseData['phone'] : '';
        $customerName = $phone !== '' ? trim((string) ($customerNames[$phone] ?? '')) : '';
        $purchaseData['customer_name'] = $customerName !== '' ? $customerName : null;

        $soldByName = trim((string) ($purchaseData['sold_by_name'] ?? ''));
        if ($soldByName === '' || $soldByName === '—') {
            $resolvedSeller = trim((string) ($sellerNamesByUserId[(int) ($purchaseData['sold_by_user_id'] ?? 0)] ?? ''));
            $purchaseData['sold_by_name'] = $resolvedSeller !== '' ? $resolvedSeller : null;
        }

        $returnsCount = (int) ($purchaseData['item_returns_count'] ?? 0);
        $returnedSaleTotal = (float) ($purchaseData['returned_sale_total'] ?? 0);
        $remainingTotal = $purchase ? (float) $purchase->remainingLineSalesTotal() : (float) ($purchaseData['total_amount'] ?? 0);
        $originalTotal = $purchase
            ? (float) \App\Services\PurchaseSaleSnapshot::originalSales($purchase)
            : (float) ($purchaseData['total_amount'] ?? 0);
        $purchaseData['remaining_amount'] = $remainingTotal;
        $purchaseData['original_total_amount'] = $originalTotal;
        $purchaseData['is_fully_returned'] = $returnsCount > 0 && $remainingTotal <= 0.02;
        $purchaseData['returned_sale_total'] = $returnedSaleTotal;
        unset($purchaseData['item_returns']);
        $latestReturn = $latestReturnsByPurchase[(int) ($purchaseData['id'] ?? 0)] ?? null;
        if ($latestReturn) {
            $purchaseData['last_return_user_name'] = $latestReturn->user_name;
            $purchaseData['last_return_at'] = $latestReturn->created_at;
            $purchaseData['last_return_notes'] = $latestReturn->notes;
        } else {
            $purchaseData['last_return_user_name'] = null;
            $purchaseData['last_return_at'] = null;
            $purchaseData['last_return_notes'] = null;
        }

        $purchaseReturns = $returnsByPurchase->get((int) ($purchaseData['id'] ?? 0), collect());
        if ($returnsCount > 0 || $purchaseReturns->isNotEmpty()) {
            try {
                $purchaseData = PurchaseHistoryEnricher::enrichArray($purchaseData, $purchaseReturns);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
    unset($purchaseData);

    $itemsArray['total_purchase_price'] = $total;

    return response($itemsArray, 200);
}


    public function store(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);

        if ($request->has('phone')) {
            $request->merge([
                'phone' => PhoneTools::normalizeIranPhone($request->input('phone')),
            ]);
        }

        $request->validate([
            'client_id' => 'nullable|string|max:64',
            'phone' => 'nullable|string|regex:/^09\d{9}$/',
            'customer_name' => 'nullable|string|max:255',
            'products' => 'required|array|min:1',
            'products.*.product_id' => [
                'nullable',
                'integer',
                Rule::exists('products', 'id')->whereNull('deleted_at'),
            ],
            'products.*.produced_good_id' => array_values(array_filter([
                'nullable',
                'integer',
                Schema::hasTable('produced_goods') ? 'exists:produced_goods,id' : null,
            ])),
            'products.*.raw_material_id' => array_values(array_filter([
                'nullable',
                'integer',
                Schema::hasTable('raw_materials') ? 'exists:raw_materials,id' : null,
            ])),
            'products.*.quantity' => 'required|numeric|min:0.001',
            'products.*.sale_price' => 'nullable|numeric|min:0',
            'products.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'products.*.size' => 'nullable|string|max:255',
            'products.*.color' => 'nullable|string|max:255',
            'use_credit' => 'nullable|boolean',
            'skip_credit_earn' => 'nullable|boolean',
            'discount_amount' => 'nullable|numeric|min:0',
            'payment_type' => 'nullable|string|in:cash,installment,debt,cheque,mixed',
            'cheque_id' => 'nullable|integer|exists:cheques,id',
            'cheque_ids' => 'nullable|array|max:20',
            'cheque_ids.*' => 'integer|exists:cheques,id',
            'installment_count' => 'required_if:payment_type,installment|integer|min:2|max:24',
            'card_amount' => 'nullable|numeric|min:0',
            'cash_amount' => 'nullable|numeric|min:0',
            'payment_settlement' => 'nullable|string|in:card,cash',
            'replace_purchase_id' => 'nullable|integer',
            'sale_date' => 'nullable|date_format:Y-m-d',
        ]);

        $phone = $request->input('phone');
        $useCredit = $request->input('use_credit', false);
        $paymentType = $request->input('payment_type', 'cash');
        $installmentCount = $request->input('installment_count');
        $chequeIds = $this->saleChequeIds($request);
        $chequeId = $chequeIds[0] ?? null;

        $staffAtelierId = $this->staffShopAtelierId($request);
        $posSale = app(ShopPosSaleService::class);

        $replacePurchase = null;
        if ($request->filled('replace_purchase_id')) {
            $replacePurchase = Purchase::query()->find($request->input('replace_purchase_id'));
            if (! $replacePurchase) {
                return response(['error' => 'فاکتور برای ویرایش یافت نشد.'], 404);
            }
            if ($staffAtelierId !== null && (int) $replacePurchase->atelier_id !== (int) $staffAtelierId) {
                return response(['error' => 'این فاکتور متعلق به فروشگاه شما نیست'], 403);
            }
            try {
                PurchaseReplaceService::assertCanReplace($replacePurchase);
            } catch (\InvalidArgumentException $e) {
                return response(['error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
            }
        }

        try {
            $preparedLines = $posSale->prepareLines($request->input('products'), $staffAtelierId);
            if (! $replacePurchase) {
                $posSale->assertStock($preparedLines);
            }
        } catch (\RuntimeException $e) {
            $status = strpos($e->getMessage(), 'یافت نشد') !== false ? 404 : 422;
            if (strpos($e->getMessage(), 'موجودی') !== false) {
                $status = 400;
            }

            return response(['error' => $e->getMessage()], $status);
        }

        $purchaseAtelierId = $replacePurchase && $replacePurchase->atelier_id
            ? (int) $replacePurchase->atelier_id
            : $posSale->purchaseAtelierId($preparedLines, $staffAtelierId);

        $clientId = $this->normalizeClientId($request->input('client_id'));
        if ($clientId !== null && ! $replacePurchase) {
            $existingPurchase = $this->findPurchaseByClientId($purchaseAtelierId, $clientId);
            if ($existingPurchase) {
                return $this->storePurchaseResponse($existingPurchase, true);
            }
        }

        // محاسبه مجموع مبلغ خرید بر اساس sale_price (با در نظر گیری تخفیف)
        $originalTotalAmount = 0;
        $productsData = [];
        foreach ($preparedLines as $line) {
            $originalTotalAmount += $line['quantity'] * $line['sale_price'];
            $productsData[] = [
                'product_id' => $line['product_id'],
                'produced_good_id' => $line['produced_good_id'],
                'raw_material_id' => $line['raw_material_id'],
                'item_name' => $line['item_name'],
                'quantity' => $line['quantity'],
                'sale_price' => $line['sale_price'],
                'purchase_price' => $line['purchase_price'],
                'size' => $line['size'] ?? null,
                'color' => $line['color'] ?? null,
            ];
        }

        // دریافت مبلغ تخفیف مستقیم (اگر وجود داشته باشد)
        $discountAmount = $request->input('discount_amount', 0);
        if ($discountAmount < 0) {
            $discountAmount = 0;
        }
        
        // مبلغ کل فاکتور (قبل از تخفیف فاکتور و اعتبار)
        $grossTotal = $originalTotalAmount;
        $discountLimitError = \App\Services\SaleDiscountService::limitError(
            (float) $discountAmount,
            (float) $grossTotal,
            $purchaseAtelierId !== null ? (int) $purchaseAtelierId : null
        );
        if ($discountLimitError) {
            return response(['message' => $discountLimitError], 422);
        }
        $amountAfterDiscount = max(0, $grossTotal - $discountAmount);
        $creditUsed = 0;
        $userShiksho = null;

        // اگر شماره تلفن وجود دارد و کاربر می‌خواهد از اعتبار استفاده کند
        if ($phone && $useCredit) {
            $userShikshoQuery = UserShiksho::where('phone', $phone);
            if ($purchaseAtelierId !== null) {
                $userShikshoQuery->where('atelier_id', $purchaseAtelierId);
            }
            $userShiksho = $userShikshoQuery->first();
            if ($userShiksho) {
                \App\Services\UserCreditGrantService::expireLapsedForUser($userShiksho);
                $userShiksho->refresh();
            }
            if ($userShiksho && $userShiksho->credit > 0) {
                $lineTotals = [];
                foreach ($preparedLines as $line) {
                    $lineTotals[] = round((float) $line['quantity'] * (float) $line['sale_price'], 2);
                }
                $allocated = \App\Services\LoyaltyCreditAllocator::allocate(
                    $lineTotals,
                    min((float) $userShiksho->credit, $amountAfterDiscount)
                );
                $creditUsed = $allocated['used'];
                foreach ($productsData as $i => &$productRow) {
                    $productRow['credit_used'] = round((float) ($allocated['shares'][$i] ?? 0), 2);
                }
                unset($productRow);
            }
        }

        $payableAmount = max(0, \App\Tools\PriceTools::roundToman($amountAfterDiscount - $creditUsed));

        $creditEarned = 0;
        $skipCreditEarn = $request->boolean('skip_credit_earn');

        // اگر تخفیف مستقیم داده نشده باشد و شماره تلفن وجود دارد و اعتبار فعال است، اعتبار جدید را محاسبه کن
        // اگر discount_amount > 0 یا skip_credit_earn باشد، اعتبار اضافه نمی‌شود
        $enableLoyaltyCredit = \App\Models\Setting::isEnabled('enable_loyalty_credit', true);
        if ($phone && $enableLoyaltyCredit && $discountAmount == 0 && ! $skipCreditEarn) {
            // محاسبه اعتبار کسب شده (بر اساس مبلغ اصلی خرید، قبل از کسر اعتبار استفاده شده)
            $creditEarned = UserShiksho::calculateCredit($originalTotalAmount, $purchaseAtelierId);
        }

        // محاسبه مبلغ هر قسط در صورت اقساطی بودن (با در نظر گیری سود ماهانه)
        $installmentAmount = null;
        $finalTotalAmount = $grossTotal;
        
        if ($paymentType === 'installment' && $installmentCount) {
            // خواندن نرخ سود ماهانه از ستینگ (پیش‌فرض: 0 یعنی بدون سود)
            $monthlyInterestRate = (float) \App\Models\Setting::get('installment_monthly_interest_rate', 0);
            
            // یک سوم مبلغ به صورت نقد (قسط اول)
            $firstInstallmentAmount = $this->roundToThreeZeroEnding($payableAmount / 3);
            
            // بقیه مبلغ (دو سوم)
            $remainingAmount = $payableAmount - $firstInstallmentAmount;
            
            // تعداد ماه‌های باقیمانده (بعد از قسط اول)
            $remainingMonths = $installmentCount - 1;
            
            if ($monthlyInterestRate > 0 && $remainingMonths > 0) {
                // محاسبه سود: مبلغ باقیمانده × نرخ سود × تعداد ماه‌های باقیمانده
                $totalInterest = $remainingAmount * ($monthlyInterestRate / 100) * $remainingMonths;
                
                // مبلغ کل با سود = مبلغ باقیمانده + سود
                $remainingAmountWithInterest = $remainingAmount + $totalInterest;
                
                // مبلغ کل نهایی = قسط اول + بقیه با سود
                $finalTotalAmount = $this->roundToThreeZeroEnding($firstInstallmentAmount + $remainingAmountWithInterest);
                
                // مبلغ هر قسط باقیمانده
                $installmentAmount = $this->roundToThreeZeroEnding($remainingAmountWithInterest / $remainingMonths);
            } else {
                // بدون سود
                $finalTotalAmount = $this->roundToThreeZeroEnding($payableAmount);
                // مبلغ هر قسط باقیمانده
                $installmentAmount = $this->roundToThreeZeroEnding($remainingAmount / $remainingMonths);
            }
        }

        $amountPaidNow = $paymentType === 'installment'
            ? $this->roundToThreeZeroEnding($finalTotalAmount / 3)
            : (float) $payableAmount;

        $installmentReserve = 0.0;
        if ($paymentType === 'installment' && $installmentCount && $installmentAmount) {
            $installmentReserve = max(0, round($finalTotalAmount - $amountPaidNow, 2));
            if (! $phone) {
                return response([
                    'error' => 'برای فروش اقساطی شماره موبایل الزامی است.',
                ], 422);
            }
        }

        try {
            $paymentBundle = $this->resolvePosPaymentMethod(
                $request,
                (string) $paymentType,
                (float) $payableAmount,
                (float) $amountPaidNow,
                $chequeId ? (int) $chequeId : null,
                $phone,
                $replacePurchase,
                $purchaseAtelierId
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response(['error' => $e->getMessage()], 422);
        }

        $paymentType = $paymentBundle['payment_type'];
        $settlement = $paymentBundle['settlement'];
        $linkedCheque = $paymentBundle['linkedCheque'];
        $amountPaidNow = $paymentBundle['amount_paid_now'];
        /** @var \App\Models\Cheque|null $postSettleCheque */
        $postSettleCheque = $paymentBundle['post_settle_cheque'] ?? null;
        $postSettleChequeAmount = round((float) ($paymentBundle['post_settle_cheque_amount'] ?? 0), 2);
        // چک بزرگ‌تر از فاکتور به purchase وصل نمی‌شود؛ فقط بخشی از آن برای نسیه تخصیص می‌خورد
        if ($postSettleCheque) {
            $chequeIds = [];
            $linkedCheque = null;
        }

        // ایجاد سبد خرید (Purchase)
        $saleAttempts = 4;
        for ($saleAttempt = 1; $saleAttempt <= $saleAttempts; $saleAttempt++) {
        try {
            DB::beginTransaction();
            if ($purchaseAtelierId) {
                \App\Services\AccountingVoucherService::lockAtelier((int) $purchaseAtelierId);
            }

            if ($replacePurchase) {
                PurchaseReplaceService::voidContents($replacePurchase);
                $preparedLines = $posSale->prepareLines($request->input('products'), $staffAtelierId);
                $posSale->assertStock($preparedLines);
                $replanned = $this->planPosSaleAmounts(
                    $request,
                    $preparedLines,
                    $purchaseAtelierId,
                    $phone,
                    $useCredit,
                    $paymentType,
                    $installmentCount,
                    $chequeId,
                    $replacePurchase
                );
                $productsData = $replanned['productsData'];
                $originalTotalAmount = $replanned['originalTotalAmount'];
                $discountAmount = $replanned['discountAmount'];
                $grossTotal = $replanned['grossTotal'];
                $creditUsed = $replanned['creditUsed'];
                $creditEarned = $replanned['creditEarned'];
                $payableAmount = $replanned['payableAmount'];
                $installmentAmount = $replanned['installmentAmount'];
                $finalTotalAmount = $replanned['finalTotalAmount'];
                $amountPaidNow = $replanned['amountPaidNow'];
                $installmentReserve = $replanned['installmentReserve'];
                $settlement = $replanned['settlement'];
                $linkedCheque = $replanned['linkedCheque'];
                $postSettleCheque = $replanned['post_settle_cheque'] ?? null;
                $postSettleChequeAmount = round((float) ($replanned['post_settle_cheque_amount'] ?? 0), 2);
                if ($postSettleCheque) {
                    $chequeIds = [];
                    $linkedCheque = null;
                }
                if (! empty($replanned['paymentType'])) {
                    $paymentType = $replanned['paymentType'];
                }
            }

            if ($creditUsed > 0 || $installmentReserve > 0) {
                $lockedQuery = UserShiksho::where('phone', $phone);
                if ($purchaseAtelierId !== null) {
                    $lockedQuery->where('atelier_id', $purchaseAtelierId);
                }
                $lockedUser = $lockedQuery->lockForUpdate()->first();
                if ($creditUsed > 0) {
                    if ($lockedUser) {
                        \App\Services\UserCreditGrantService::expireLapsedForUser($lockedUser);
                        $lockedUser->refresh();
                    }
                    if (! $lockedUser || (float) $lockedUser->credit + 0.001 < $creditUsed) {
                        throw new \RuntimeException('اعتبار مشتری کافی نیست.');
                    }
                    $lockedUser->useCredit($creditUsed);
                }
                if ($installmentReserve > 0) {
                    if (! $lockedUser || (float) $lockedUser->installment_credit + 0.001 < $installmentReserve) {
                        throw new \RuntimeException('سقف اعتبار اقساطی کافی نیست.');
                    }
                    $lockedUser->useInstallmentCredit($installmentReserve);
                }
                $userShiksho = $lockedUser;
            }

            $lockedCheques = collect();
            foreach ($chequeIds as $id) {
                $row = Cheque::query()
                    ->where('id', $id)
                    ->where('type', Cheque::TYPE_RECEIVED)
                    ->where('status', Cheque::STATUS_PENDING)
                    ->where(function ($q) use ($replacePurchase) {
                        $q->whereNull('purchase_id');
                        if ($replacePurchase) {
                            $q->orWhere('purchase_id', $replacePurchase->id);
                        }
                    })
                    ->lockForUpdate()
                    ->first();

                if (! $row) {
                    DB::rollBack();

                    return response(['error' => 'چک برای اتصال به فروش در دسترس نیست.'], 422);
                }
                $lockedCheques->push($row);
            }
            $linkedCheque = $lockedCheques->first();

            $purchasePayload = array_merge($this->saleActorFields($request), [
                'phone' => $phone,
                'total_amount' => $paymentType === 'installment' ? $finalTotalAmount : $grossTotal,
                'discount_amount' => round((float) $discountAmount, 2),
                'credit_used' => $creditUsed,
                'credit_earned' => $creditEarned,
                'payment_type' => $paymentType,
                'cheque_id' => $linkedCheque ? $linkedCheque->id : null,
                'card_amount' => $settlement['card_amount'],
                'cash_amount' => $settlement['cash_amount'],
                'is_debt_settled' => false,
                'installment_count' => $paymentType === 'installment' ? $installmentCount : null,
                'installment_amount' => $installmentAmount,
                'atelier_id' => $purchaseAtelierId,
            ]);

            if (Schema::hasColumn('purchases', 'dining_mode')) {
                $diningMode = strtolower(trim((string) $request->input('dining_mode', '')));
                $purchasePayload['dining_mode'] = in_array($diningMode, ['hall', 'takeaway'], true)
                    ? $diningMode
                    : null;
            }
            if (Schema::hasColumn('purchases', 'customer_note')) {
                $note = trim((string) $request->input('customer_note', ''));
                $purchasePayload['customer_note'] = $note !== '' ? mb_substr($note, 0, 2000) : null;
            }

            $saleCreatedAt = null;
            if ($request->filled('sale_date')) {
                try {
                    $saleCreatedAt = \Carbon\Carbon::createFromFormat(
                        'Y-m-d',
                        $request->input('sale_date'),
                        'Asia/Tehran'
                    )->setTimeFrom(now('Asia/Tehran'));
                } catch (\Throwable $e) {
                    DB::rollBack();

                    return response(['error' => 'تاریخ فروش نامعتبر است.'], 422);
                }
            }

            if ($replacePurchase) {
                $replacePurchase->fill($purchasePayload);
                if ($saleCreatedAt) {
                    $replacePurchase->created_at = $saleCreatedAt;
                    $replacePurchase->updated_at = $saleCreatedAt;
                }
                $replacePurchase->save();
                $purchase = $replacePurchase;
            } else {
                $purchasePayload['client_id'] = $clientId;
                $purchase = new Purchase($purchasePayload);
                if ($saleCreatedAt) {
                    $purchase->created_at = $saleCreatedAt;
                    $purchase->updated_at = $saleCreatedAt;
                }
                $purchase->save();
                \App\Services\DailyTicketNumberService::assign($purchase);
            }

            foreach ($lockedCheques as $row) {
                $row->update(['purchase_id' => $purchase->id]);
            }

            $purchasedProducts = [];
            $lineCreditColumn = Schema::hasColumn('purchased_products', 'credit_used');
            foreach ($productsData as $productData) {
                $payload = [
                    'purchase_id' => $purchase->id,
                    'product_id' => $productData['product_id'],
                    'produced_good_id' => $productData['produced_good_id'],
                    'raw_material_id' => $productData['raw_material_id'],
                    'item_name' => $productData['item_name'],
                    'quantity' => $productData['quantity'],
                    'purchase_price' => $productData['purchase_price'],
                    'sale_price' => $productData['sale_price'],
                    'size' => $productData['size'] ?? null,
                    'color' => $productData['color'] ?? null,
                ];
                if ($lineCreditColumn) {
                    $payload['credit_used'] = round((float) ($productData['credit_used'] ?? 0), 2);
                }
                $purchasedProducts[] = PurchasedProduct::create($payload);
            }

            $posSale->commitStock($preparedLines, $purchasedProducts);
            if ($creditUsed > 0) {
                $actor = $this->shopRequestActor($request);
                $actorName = $actor instanceof \App\Models\User
                    ? $actor->shopDisplayName()
                    : ($actor ? trim($actor->name.' '.($actor->last_name ?? '')) : null);
                \App\Services\CustomerCreditExpenseService::recordCreditUsed($purchase, $actorName ?: null);
            }
            $purchase->load(['purchasedProducts', 'cheque']);
            if ($linkedCheque) {
                \App\Services\AccountingMiscPoster::reverseReceivedCheque($linkedCheque);
            }
            \App\Services\AccountingSalePoster::post($purchase);
            if ($paymentType === 'installment' && $installmentCount && $installmentAmount) {
                $this->createInstallments($purchase, $installmentCount, $installmentAmount, $finalTotalAmount);
            }
            if ($postSettleCheque && $postSettleChequeAmount >= 0.01 && $paymentType === 'debt') {
                $this->allocateChequeToDebtPurchase(
                    $purchase,
                    $postSettleCheque,
                    $postSettleChequeAmount
                );
            }
            DB::commit();
            break;
        } catch (QueryException $e) {
            DB::rollBack();
            if ($saleAttempt < $saleAttempts && \App\Services\AccountingVoucherService::isDeadlockException($e)) {
                usleep(50000 * $saleAttempt);
                continue;
            }
            if ($clientId !== null && $this->isDuplicateClientIdException($e)) {
                $existingPurchase = $this->findPurchaseByClientId($purchaseAtelierId, $clientId);
                if ($existingPurchase) {
                    return $this->storePurchaseResponse($existingPurchase, true);
                }
            }

            throw $e;
        } catch (\RuntimeException $e) {
            DB::rollBack();

            return response(['error' => $e->getMessage()], 400);
        }
        }

        $customerNameInput = trim((string) $request->input('customer_name', ''));
        if ($phone && $customerNameInput !== '' && Schema::hasColumn('user_shiksho', 'name')) {
            $customerNameInput = mb_substr($customerNameInput, 0, 255);
            $namedUser = UserShiksho::firstOrCreate(
                ['phone' => $phone, 'atelier_id' => $purchaseAtelierId],
                [
                    'name' => $customerNameInput,
                    'credit' => 0,
                    'installment_credit' => 0,
                    'credit_last_updated_at' => now(),
                ]
            );
            if (! $namedUser->wasRecentlyCreated && trim((string) $namedUser->name) !== $customerNameInput) {
                $namedUser->update(['name' => $customerNameInput]);
            }
        }

        // اعتبار کسب‌شده باید هم برای فروش جدید و هم بعد از ویرایش/جایگزینی فاکتور اعمال شود.
        // پیامک فقط برای فروش جدید فرستاده می‌شود (ویرایش پیامک تکراری نمی‌زند).
        $smsMeta = \App\Exceptions\InsufficientShopSmsQuotaException::sideEffectFields(false, false);
        if ($phone) {
            $enableLoyaltyCredit = \App\Models\Setting::isEnabled('enable_loyalty_credit', true);

            if ($enableLoyaltyCredit && $creditEarned > 0) {
                UserShiksho::updateCredit($phone, $creditEarned, $purchaseAtelierId);
            }

            if (! $replacePurchase) {
                if ($enableLoyaltyCredit && $creditEarned > 0) {
                    try {
                        SmsTools::sendLoyaltyCreditSms(
                            $phone,
                            $creditEarned,
                            $purchaseAtelierId,
                            (string) $purchase->id,
                            $customerNameInput
                        );
                        $smsMeta = \App\Exceptions\InsufficientShopSmsQuotaException::sideEffectFields(false);
                    } catch (\App\Exceptions\InsufficientShopSmsQuotaException) {
                        $smsMeta = \App\Exceptions\InsufficientShopSmsQuotaException::sideEffectFields(true);
                    }
                } else {
                    try {
                        SmsTools::sendPurchaseThanksSms($phone, $purchaseAtelierId, (string) $purchase->id);
                        $smsMeta = \App\Exceptions\InsufficientShopSmsQuotaException::sideEffectFields(false);
                    } catch (\App\Exceptions\InsufficientShopSmsQuotaException) {
                        $smsMeta = \App\Exceptions\InsufficientShopSmsQuotaException::sideEffectFields(true);
                    }
                }

                if ($enableLoyaltyCredit) {
                    UserShiksho::renewCreditExpiry($phone, $purchaseAtelierId);
                }

                CustomerPhone::createNewPhone($phone);
            } elseif ($enableLoyaltyCredit) {
                UserShiksho::renewCreditExpiry($phone, $purchaseAtelierId);
            }
        }

        return $this->storePurchaseResponse($purchase, false, (bool) $replacePurchase, $smsMeta);
    }

    /** کاربری که این فروش را ثبت کرده. */
    protected function saleActorFields(Request $request): array
    {
        if (! Schema::hasColumn('purchases', 'sold_by_name')) {
            return [];
        }

        $actor = $this->shopRequestActor($request);
        if (! $actor) {
            return [];
        }

        $full = $actor instanceof \App\Models\User
            ? $actor->shopDisplayName()
            : trim(trim((string) ($actor->name ?? '')).' '.trim((string) ($actor->last_name ?? '')));
        if ($full === '') {
            $full = trim((string) ($actor->phone ?? ''));
        }

        $fields = [
            'sold_by_name' => $full !== '' ? mb_substr($full, 0, 120) : null,
        ];
        if (Schema::hasColumn('purchases', 'sold_by_user_id')) {
            $fields['sold_by_user_id'] = $actor instanceof \App\Models\User ? (int) $actor->id : null;
        }

        return $fields;
    }

    protected function normalizeClientId($clientId): ?string
    {
        if ($clientId === null) {
            return null;
        }

        $clientId = trim((string) $clientId);

        return $clientId !== '' ? $clientId : null;
    }

    protected function findPurchaseByClientId(?int $atelierId, string $clientId): ?Purchase
    {
        $query = Purchase::query()->where('client_id', $clientId);

        if ($atelierId !== null) {
            $query->where('atelier_id', $atelierId);
        } else {
            $query->whereNull('atelier_id');
        }

        return $query->first();
    }

    protected function isDuplicateClientIdException(QueryException $e): bool
    {
        $errorCode = (int) ($e->errorInfo[1] ?? 0);

        return $errorCode === 1062 || strpos(strtolower($e->getMessage()), 'duplicate') !== false;
    }

    protected function storePurchaseResponse(Purchase $purchase, bool $alreadyExists, bool $replaced = false, array $smsMeta = [])
    {
        $purchase->load(['purchasedProducts.product', 'purchasedProducts.producedGood', 'purchasedProducts.rawMaterial']);
        if ($purchase->isInstallment()) {
            $purchase->load('installments');
        }
        if ($purchase->isDebt()) {
            $purchase->setAttribute('payable_amount', $purchase->payableAmount());
            $purchase->setAttribute('payment_type_label', 'قرضی');
            [$refundCash, $refundCard] = PurchaseItemReturnService::refundableCashCard($purchase);
            $purchase->setAttribute('refundable_cash_amount', $refundCash);
            $purchase->setAttribute('refundable_card_amount', $refundCard);
        }
        if ($purchase->isCheque()) {
            $purchase->load('cheque');
            $purchase->setAttribute('payable_amount', $purchase->payableAmount());
            $purchase->setAttribute('is_cheque_settled', $purchase->isChequeSettled());
            $purchase->setAttribute('outstanding_cheque_amount', $purchase->outstandingChequeAmount());
            $purchase->setAttribute('cheque_amount', $purchase->chequeAmount());
            $purchase->setAttribute('immediate_paid_amount', $purchase->immediatePaidAmount());
            $purchase->setAttribute(
                'payment_type_label',
                $purchase->immediatePaidAmount() > 0.02 ? 'نقد/کارت + چک' : 'چکی'
            );
        }

        $payload = $purchase->toArray();
        $payload['id'] = $purchase->id;
        $payload['daily_ticket_number'] = $purchase->daily_ticket_number;
        $payload['dailyTicketNumber'] = $purchase->daily_ticket_number;
        $payload['already_exists'] = $alreadyExists;
        $payload['replaced'] = $replaced;
        if ($smsMeta !== []) {
            $payload = array_merge($payload, $smsMeta);
        }

        if ($alreadyExists) {
            $payload['code'] = 'duplicate_client_id';
            $payload['message'] = 'این فاکتور قبلاً با همین client_id ثبت شده است.';
        } elseif ($replaced) {
            $payload['message'] = 'فاکتور با سبد جدید جایگزین شد.';
        }

        return response($payload, ($alreadyExists || $replaced) ? 200 : 201);
    }

    public function show(Purchase $purchase)
    {
        $purchase->load([
            'purchasedProducts.product',
            'purchasedProducts.producedGood',
            'purchasedProducts.rawMaterial',
            'shopTable',
        ]);
        $returnRows = null;
        if (Schema::hasTable('purchase_item_returns')) {
            $purchase->load([
                'itemReturns' => fn ($q) => $q->orderByDesc('id')
                    ->with(PurchaseHistoryEnricher::returnItemRelations()),
            ]);
            $purchase->loadCount('itemReturns');
            $purchase->loadSum('itemReturns as returned_sale_total', 'return_sale_total');
            $returnsCount = (int) ($purchase->item_returns_count ?? 0);
            $remainingTotal = (float) $purchase->remainingLineSalesTotal();
            $purchase->setAttribute('remaining_amount', $remainingTotal);
            $purchase->setAttribute('original_total_amount', \App\Services\PurchaseSaleSnapshot::originalSales($purchase));
            $purchase->setAttribute('is_fully_returned', $returnsCount > 0 && $remainingTotal <= 0.02);
            $latestReturn = $purchase->itemReturns->first();
            $purchase->setAttribute('last_return_user_name', $latestReturn?->user_name);
            $purchase->setAttribute('last_return_at', $latestReturn?->created_at);
            $purchase->setAttribute('last_return_notes', $latestReturn?->notes);
            $returnRows = $purchase->itemReturns;
            $returnHistory = $returnRows->map(function (\App\Models\PurchaseItemReturn $row) {
                return [
                    'id' => (int) $row->id,
                    'item_name' => $row->itemName(),
                    'quantity' => (float) $row->quantity,
                    'sale_price' => (float) $row->sale_price,
                    'return_sale_total' => (float) $row->return_sale_total,
                    'cash_refunded' => (float) ($row->cash_refunded ?? 0),
                    'card_refunded' => (float) ($row->card_refunded ?? 0),
                    'credit_used_refund' => (float) ($row->credit_used_refund ?? 0),
                    'user_name' => $row->user_name,
                    'notes' => $row->notes,
                    'created_at' => $row->created_at,
                    'size' => $row->size,
                    'color' => $row->color,
                ];
            })->values()->all();
            $purchase->unsetRelation('itemReturns');
            $purchase->setAttribute('item_returns', $returnHistory);
        }
        if ($purchase->isInstallment()) {
            $purchase->load('installments');
        }
        $snapshot = \App\Services\PurchaseSaleSnapshot::forPurchase($purchase);
        [$refundCash, $refundCard] = $purchase->isDebt()
            ? PurchaseItemReturnService::refundableCashCard($purchase)
            : [(float) $snapshot['remaining_cash'], (float) $snapshot['remaining_card']];
        $purchase->setAttribute('refundable_cash_amount', $refundCash);
        $purchase->setAttribute('refundable_card_amount', $refundCard);
        if ($purchase->isDebt()) {
            $purchase->setAttribute('payable_amount', $purchase->payableAmount());
            $purchase->setAttribute('payment_type_label', 'قرضی');
        }
        if ($purchase->isCheque()) {
            $purchase->load('cheque');
            $purchase->setAttribute('payable_amount', $purchase->payableAmount());
            $purchase->setAttribute('is_cheque_settled', $purchase->isChequeSettled());
            $purchase->setAttribute('outstanding_cheque_amount', $purchase->outstandingChequeAmount());
            $purchase->setAttribute('cheque_amount', $purchase->chequeAmount());
            $purchase->setAttribute('immediate_paid_amount', $purchase->immediatePaidAmount());
            $purchase->setAttribute(
                'payment_type_label',
                $purchase->immediatePaidAmount() > 0.02 ? 'نقد/کارت + چک' : 'چکی'
            );
        }

        $payload = $purchase->toArray();
        if ($returnRows !== null) {
            try {
                $payload = PurchaseHistoryEnricher::enrichArray($payload, $returnRows);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response($payload, 200);
    }

    public function update(Request $request, Purchase $purchase)
    {
        $request->validate([
            'phone' => 'sometimes|nullable|string|digits:11',
            'total_amount' => 'sometimes|required|numeric|min:0',
            'credit_used' => 'sometimes|required|numeric|min:0',
            'credit_earned' => 'sometimes|required|numeric|min:0',
        ]);

        $purchase->update($request->only(['phone', 'total_amount', 'credit_used', 'credit_earned']));

        return response($purchase->load([
            'purchasedProducts.product',
            'purchasedProducts.producedGood',
            'purchasedProducts.rawMaterial',
        ]), 200);
    }

    public function destroy(Purchase $purchase)
    {
        DB::transaction(function () use ($purchase) {
            $purchase->load([
                'purchasedProducts.product',
                'purchasedProducts.producedGood',
                'purchasedProducts.rawMaterial',
                'installments',
                'cheque',
            ]);
            $posSale = app(ShopPosSaleService::class);
            foreach ($purchase->purchasedProducts as $line) {
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }
                if ($line->product_id && $line->product) {
                    $line->product->increment('quantity', $qty);
                } else {
                    $posSale->restoreStock($line, $qty);
                }
            }
            $this->restoreCustomerOnVoidedSale($purchase);
            if (Schema::hasColumn('cheques', 'purchase_id')) {
                Cheque::query()
                    ->where('purchase_id', $purchase->id)
                    ->where('status', Cheque::STATUS_PENDING)
                    ->update(['purchase_id' => null]);
            }
            if ($purchase->cheque && $purchase->cheque->status === Cheque::STATUS_PENDING) {
                $purchase->cheque->update(['purchase_id' => null]);
            }
            if ((int) $purchase->atelier_id > 0) {
                \App\Services\CustomerCreditExpenseService::removeCreditUsedForPurchase(
                    (int) $purchase->atelier_id,
                    (int) $purchase->id
                );
            }
            \App\Services\AccountingSalePoster::reversePurchase($purchase);
            $purchase->delete();
        });
        return response(['message' => 'سبد خرید حذف شد'], 200);
    }

    protected function restoreCustomerOnVoidedSale(Purchase $purchase): void
    {
        if (! $purchase->phone) {
            return;
        }

        $query = UserShiksho::where('phone', $purchase->phone);
        if ($purchase->atelier_id !== null) {
            $query->where('atelier_id', $purchase->atelier_id);
        }
        $customer = $query->lockForUpdate()->first();
        if (! $customer) {
            return;
        }

        $earned = round((float) $purchase->credit_earned, 2);
        $used = round((float) $purchase->credit_used, 2);
        if ($earned >= 0.01) {
            $customer->credit = max(0, round((float) $customer->credit - $earned, 2));
        } elseif ($used >= 0.01) {
            $customer->credit = round((float) $customer->credit + $used, 2);
        }

        $unpaidReserve = round((float) $purchase->installments
            ->where('is_paid', false)
            ->sum('amount'), 2);
        if ($unpaidReserve >= 0.01) {
            $customer->installment_credit = round((float) $customer->installment_credit + $unpaidReserve, 2);
        }
        $customer->save();
    }

    /**
     * نرمال‌سازی روش پرداخت فروش (نقد / نسیه / چک / ترکیبی).
     *
     * @return array{
     *   payment_type: string,
     *   settlement: array{card_amount: float, cash_amount: float},
     *   linkedCheque: ?\App\Models\Cheque,
     *   debt_residual: float,
     *   amount_paid_now: float
     * }
     */
    /**
     * @return array<int, int>
     */
    private function saleChequeIds(Request $request): array
    {
        $ids = [];
        $many = $request->input('cheque_ids', []);
        if (is_array($many)) {
            foreach ($many as $id) {
                $n = (int) $id;
                if ($n > 0) {
                    $ids[] = $n;
                }
            }
        }
        $single = (int) $request->input('cheque_id');
        if ($single > 0) {
            $ids[] = $single;
        }

        return array_values(array_unique($ids));
    }

    private function resolvePosPaymentMethod(
        Request $request,
        string $paymentType,
        float $payableAmount,
        float $amountPaidNowHint,
        ?int $chequeId,
        ?string $phone,
        $replacePurchase,
        $purchaseAtelierId
    ): array {
        if ($paymentType === 'installment') {
            return [
                'payment_type' => 'installment',
                'settlement' => $this->resolvePurchaseSettlement($request, $amountPaidNowHint),
                'linkedCheque' => null,
                'debt_residual' => 0.0,
                'amount_paid_now' => round($amountPaidNowHint, 2),
            ];
        }

        $linkedCheque = null;
        $chequeAmount = 0.0;
        $saleChequeIdList = $this->saleChequeIds($request);
        if ($saleChequeIdList !== []) {
            foreach ($saleChequeIdList as $id) {
                $row = $this->assertSaleChequeAvailable(
                    $id,
                    $payableAmount,
                    $replacePurchase,
                    $purchaseAtelierId,
                    in_array($paymentType, ['cheque', 'mixed', 'debt'], true)
                );
                $chequeAmount += round((float) $row->amount, 2);
                if (! $linkedCheque) {
                    $linkedCheque = $row;
                }
            }
            $chequeAmount = round($chequeAmount, 2);
            // چند چک که جمع‌شان از فاکتور بیشتر شود فقط وقتی مجاز است که دقیقاً یک چک باشد
            if (count($saleChequeIdList) > 1 && $chequeAmount > $payableAmount + 0.02) {
                throw new \RuntimeException('جمع چک‌ها بیشتر از مبلغ قابل پرداخت فروش است.');
            }
        } elseif ($paymentType === 'cheque') {
            throw new \RuntimeException('برای فروش چکی، cheque_id الزامی است.');
        }

        if ($paymentType === 'cash') {
            $settlement = $this->resolvePurchaseSettlement($request, $payableAmount);

            return [
                'payment_type' => 'cash',
                'settlement' => $settlement,
                'linkedCheque' => null,
                'debt_residual' => 0.0,
                'amount_paid_now' => round($settlement['card_amount'] + $settlement['cash_amount'], 2),
            ];
        }

        if ($paymentType === 'cheque') {
            // چک بزرگ‌تر از فاکتور: فروش نسیه + تخصیص بخشی از چک (مانده چک برای تسویه‌های بعدی)
            if ($linkedCheque && $chequeAmount > $payableAmount + 0.02) {
                if (! $phone) {
                    throw new \RuntimeException('برای استفاده از چک بزرگ‌تر از فاکتور، شماره موبایل الزامی است.');
                }

                return [
                    'payment_type' => 'debt',
                    'settlement' => ['card_amount' => 0.0, 'cash_amount' => 0.0],
                    'linkedCheque' => null,
                    'debt_residual' => round($payableAmount, 2),
                    'amount_paid_now' => 0.0,
                    'post_settle_cheque' => $linkedCheque,
                    'post_settle_cheque_amount' => round($payableAmount, 2),
                ];
            }

            $immediateDue = round(max(0, $payableAmount - $chequeAmount), 2);
            if ($immediateDue <= 0.02) {
                $settlement = ['card_amount' => 0.0, 'cash_amount' => 0.0];
            } else {
                $settlement = $this->resolvePurchaseSettlement($request, $immediateDue);
            }
            if (abs($chequeAmount + $settlement['card_amount'] + $settlement['cash_amount'] - $payableAmount) > 0.02) {
                throw new \RuntimeException('جمع نقد + کارت + چک باید برابر مبلغ قابل پرداخت باشد.');
            }

            return [
                'payment_type' => 'cheque',
                'settlement' => $settlement,
                'linkedCheque' => $linkedCheque,
                'debt_residual' => 0.0,
                'amount_paid_now' => round($settlement['card_amount'] + $settlement['cash_amount'], 2),
            ];
        }

        // debt یا mixed: نقد/کارت/چک اختیاری؛ مانده = نسیه
        $card = round(max(0, (float) $request->input('card_amount', 0)), 2);
        $cash = round(max(0, (float) $request->input('cash_amount', 0)), 2);

        if ($paymentType === 'debt' && $card < 0.01 && $cash < 0.01 && ! $linkedCheque) {
            if (! $phone) {
                throw new \RuntimeException('برای فروش نسیه شماره موبایل الزامی است.');
            }

            return [
                'payment_type' => 'debt',
                'settlement' => ['card_amount' => 0.0, 'cash_amount' => 0.0],
                'linkedCheque' => null,
                'debt_residual' => round($payableAmount, 2),
                'amount_paid_now' => 0.0,
            ];
        }

        $covered = round($cash + $card + $chequeAmount, 2);
        if ($covered > $payableAmount + 0.02) {
            throw new \RuntimeException('جمع نقد + کارت + چک بیشتر از مبلغ قابل پرداخت است.');
        }

        $debtResidual = round(max(0, $payableAmount - $covered), 2);
        if ($debtResidual > 0.02 && ! $phone) {
            throw new \RuntimeException('برای مانده نسیه شماره موبایل الزامی است.');
        }

        // فاکتور رایگان (مبلغ ۰): بدون روش پرداخت هم مجاز است
        if ($paymentType === 'mixed' && $payableAmount > 0.02 && $covered < 0.02 && $debtResidual < 0.02) {
            throw new \RuntimeException('در حالت ترکیبی حداقل یکی از نقد، کارت، چک یا نسیه را مشخص کنید.');
        }

        $normalized = 'cash';
        if ($debtResidual > 0.02) {
            $normalized = 'debt';
        } elseif ($linkedCheque) {
            $normalized = 'cheque';
        }

        return [
            'payment_type' => $normalized,
            'settlement' => [
                'card_amount' => $card,
                'cash_amount' => $cash,
            ],
            'linkedCheque' => $linkedCheque,
            'debt_residual' => $debtResidual,
            'amount_paid_now' => round($cash + $card, 2),
        ];
    }

    private function assertSaleChequeAvailable(
        int $chequeId,
        float $payableAmount,
        $replacePurchase,
        $purchaseAtelierId,
        bool $allowPartialCover
    ) {
        $linkedCheque = Cheque::find($chequeId);
        if (! $linkedCheque) {
            throw new \RuntimeException('چک یافت نشد.');
        }
        if ($linkedCheque->type !== Cheque::TYPE_RECEIVED) {
            throw new \RuntimeException('فقط چک دریافتی قابل اتصال به فروش است.');
        }
        if ($linkedCheque->status !== Cheque::STATUS_PENDING) {
            throw new \RuntimeException('فقط چک در انتظار وصول قابل اتصال به فروش است.');
        }
        if ($linkedCheque->purchase_id
            && (! $replacePurchase || (int) $linkedCheque->purchase_id !== (int) $replacePurchase->id)) {
            throw new \RuntimeException('این چک قبلاً به فروش دیگری وصل شده است.');
        }
        if ($purchaseAtelierId !== null && (int) $linkedCheque->atelier_id !== (int) $purchaseAtelierId) {
            throw new \RuntimeException('چک متعلق به این فروشگاه نیست.');
        }

        $chequeAmount = round((float) $linkedCheque->amount, 2);
        if ($chequeAmount <= 0) {
            throw new \RuntimeException('مبلغ چک نامعتبر است.');
        }
        // چک بزرگ‌تر از فاکتور مجاز است (تخصیص جزئی روی نسیه / یا پوشش کامل)

        return $linkedCheque;
    }

    /**
     * تسویهٔ پرداخت در لحظهٔ فروش: کارت / نقد دستی (جمع باید برابر مبلغ پرداختی باشد).
     *
     * @return array{card_amount: float, cash_amount: float}
     */
    private function resolvePurchaseSettlement(Request $request, float $amountPaidNow): array
    {
        $card = (float) $request->input('card_amount', 0);
        $cash = (float) $request->input('cash_amount', 0);
        $settlement = $request->input('payment_settlement');

        if ($card <= 0 && $cash <= 0 && $settlement === 'card') {
            $card = $amountPaidNow;
        } elseif ($card <= 0 && $cash <= 0 && $settlement === 'cash') {
            $cash = $amountPaidNow;
        } elseif ($card <= 0 && $cash <= 0) {
            $cash = $amountPaidNow;
        }

        if (abs(($card + $cash) - $amountPaidNow) > 0.02) {
            abort(response()->json([
                'message' => 'جمع مبلغ کارت و نقد باید برابر مبلغ پرداختی باشد.',
                'amount_paid' => $amountPaidNow,
                'card_amount' => $card,
                'cash_amount' => $cash,
            ], 422));
        }

        return [
            'card_amount' => round($card, 2),
            'cash_amount' => round($cash, 2),
        ];
    }

    private function roundToThreeZeroEnding($number)
    {
        return PriceTools::roundSalePrice((float) $number);
    }

    /**
     * محاسبه مبالغ فروش پس از آماده‌سازی خطوط (مثلاً بعد از خالی کردن فاکتور قبلی).
     *
     * @param  array<int, array<string, mixed>>  $preparedLines
     * @return array<string, mixed>
     */
    protected function planPosSaleAmounts(
        Request $request,
        array $preparedLines,
        ?int $purchaseAtelierId,
        $phone,
        $useCredit,
        $paymentType,
        $installmentCount,
        $chequeId,
        ?Purchase $replacePurchase = null
    ): array {
        $originalTotalAmount = 0;
        $productsData = [];
        foreach ($preparedLines as $line) {
            $originalTotalAmount += $line['quantity'] * $line['sale_price'];
            $productsData[] = [
                'product_id' => $line['product_id'],
                'produced_good_id' => $line['produced_good_id'],
                'raw_material_id' => $line['raw_material_id'],
                'item_name' => $line['item_name'],
                'quantity' => $line['quantity'],
                'sale_price' => $line['sale_price'],
                'purchase_price' => $line['purchase_price'],
                'size' => $line['size'] ?? null,
                'color' => $line['color'] ?? null,
            ];
        }

        $discountAmount = $request->input('discount_amount', 0);
        if ($discountAmount < 0) {
            $discountAmount = 0;
        }

        $grossTotal = $originalTotalAmount;
        $discountLimitError = \App\Services\SaleDiscountService::limitError(
            (float) $discountAmount,
            (float) $grossTotal,
            $purchaseAtelierId !== null ? (int) $purchaseAtelierId : null
        );
        if ($discountLimitError) {
            throw new \RuntimeException($discountLimitError);
        }
        $amountAfterDiscount = max(0, $grossTotal - $discountAmount);
        $creditUsed = 0;
        $creditShares = [];
        $lineTotals = [];
        foreach ($productsData as $row) {
            $lineTotals[] = round((float) $row['quantity'] * (float) $row['sale_price'], 2);
        }
        if ($phone && $useCredit) {
            $userShikshoQuery = UserShiksho::where('phone', $phone);
            if ($purchaseAtelierId !== null) {
                $userShikshoQuery->where('atelier_id', $purchaseAtelierId);
            }
            $userShiksho = $userShikshoQuery->lockForUpdate()->first();
            if ($userShiksho && $userShiksho->credit > 0) {
                $allocated = \App\Services\LoyaltyCreditAllocator::allocate(
                    $lineTotals,
                    min((float) $userShiksho->credit, $amountAfterDiscount)
                );
                $creditShares = $allocated['shares'];
                $creditUsed = $allocated['used'];
            }
        }
        foreach ($productsData as $i => &$row) {
            $row['credit_used'] = round((float) ($creditShares[$i] ?? 0), 2);
        }
        unset($row);
        $payableAmount = max(0, PriceTools::roundToman($amountAfterDiscount - $creditUsed));
        $creditEarned = 0;
        $skipCreditEarn = $request->boolean('skip_credit_earn');
        $enableLoyaltyCredit = \App\Models\Setting::isEnabled('enable_loyalty_credit', true);
        if ($phone && $enableLoyaltyCredit && $discountAmount == 0 && ! $skipCreditEarn) {
            $creditEarned = UserShiksho::calculateCredit($originalTotalAmount, $purchaseAtelierId);
        }

        $installmentAmount = null;
        $finalTotalAmount = $grossTotal;
        if ($paymentType === 'installment' && $installmentCount) {
            $monthlyInterestRate = (float) \App\Models\Setting::get('installment_monthly_interest_rate', 0);
            $firstInstallmentAmount = $this->roundToThreeZeroEnding($payableAmount / 3);
            $remainingAmount = $payableAmount - $firstInstallmentAmount;
            $remainingMonths = $installmentCount - 1;
            if ($monthlyInterestRate > 0 && $remainingMonths > 0) {
                $totalInterest = $remainingAmount * ($monthlyInterestRate / 100) * $remainingMonths;
                $remainingAmountWithInterest = $remainingAmount + $totalInterest;
                $finalTotalAmount = $this->roundToThreeZeroEnding($firstInstallmentAmount + $remainingAmountWithInterest);
                $installmentAmount = $this->roundToThreeZeroEnding($remainingAmountWithInterest / $remainingMonths);
            } else {
                $finalTotalAmount = $this->roundToThreeZeroEnding($payableAmount);
                $installmentAmount = $this->roundToThreeZeroEnding($remainingAmount / $remainingMonths);
            }
        }

        $amountPaidNow = $paymentType === 'installment'
            ? $this->roundToThreeZeroEnding($finalTotalAmount / 3)
            : (float) $payableAmount;

        $installmentReserve = 0.0;
        if ($paymentType === 'installment' && $installmentCount && $installmentAmount) {
            $installmentReserve = max(0, round($finalTotalAmount - $amountPaidNow, 2));
            if (! $phone) {
                throw new \RuntimeException('برای فروش اقساطی شماره موبایل الزامی است.');
            }
        }

        $paymentBundle = $this->resolvePosPaymentMethod(
            $request,
            (string) $paymentType,
            (float) $payableAmount,
            (float) $amountPaidNow,
            $chequeId ? (int) $chequeId : null,
            $phone,
            $replacePurchase,
            $purchaseAtelierId
        );

        $paymentType = $paymentBundle['payment_type'];
        $settlement = $paymentBundle['settlement'];
        $linkedCheque = $paymentBundle['linkedCheque'];
        $amountPaidNow = $paymentBundle['amount_paid_now'];
        $postSettleCheque = $paymentBundle['post_settle_cheque'] ?? null;
        $postSettleChequeAmount = round((float) ($paymentBundle['post_settle_cheque_amount'] ?? 0), 2);
        if ($postSettleCheque) {
            $linkedCheque = null;
        }

        return [
            'productsData' => $productsData,
            'originalTotalAmount' => $originalTotalAmount,
            'discountAmount' => $discountAmount,
            'grossTotal' => $grossTotal,
            'creditUsed' => $creditUsed,
            'creditEarned' => $creditEarned,
            'payableAmount' => $payableAmount,
            'installmentAmount' => $installmentAmount,
            'finalTotalAmount' => $finalTotalAmount,
            'amountPaidNow' => $amountPaidNow,
            'installmentReserve' => $installmentReserve,
            'settlement' => $settlement,
            'post_settle_cheque' => $postSettleCheque,
            'post_settle_cheque_amount' => $postSettleChequeAmount,
            'linkedCheque' => $linkedCheque,
            'paymentType' => $paymentType,
        ];
    }
     





    /**
     * تخصیص بخشی از چک دریافتی به فاکتور نسیه (بدون وصل کردن کل چک به فروش).
     */
    private function allocateChequeToDebtPurchase(
        Purchase $purchase,
        Cheque $cheque,
        float $amount
    ): void {
        if (! Schema::hasTable('purchase_debt_payments')
            || ! Schema::hasColumn('purchase_debt_payments', 'cheque_id')
        ) {
            throw new \RuntimeException('برای تخصیص چک به نسیه، ستون cheque_id روی purchase_debt_payments لازم است.');
        }

        $amount = round($amount, 2);
        if ($amount < 0.01) {
            return;
        }

        $locked = Cheque::query()
            ->where('id', $cheque->id)
            ->lockForUpdate()
            ->first();
        if (! $locked
            || $locked->type !== Cheque::TYPE_RECEIVED
            || $locked->status !== Cheque::STATUS_PENDING
            || $locked->purchase_id
        ) {
            throw new \RuntimeException('چک برای تخصیص به نسیه در دسترس نیست.');
        }

        $locked->load('debtPayments');
        $available = $locked->availableForDebtAmount();
        if (($amount - $available) > 0.02) {
            throw new \RuntimeException('مانده قابل تخصیص چک کافی نیست.');
        }

        if ($locked->allocatedToDebtAmount() < 0.01) {
            \App\Services\AccountingMiscPoster::reverseReceivedCheque($locked);
        }

        $payment = PurchaseDebtPayment::create([
            'purchase_id' => $purchase->id,
            'cheque_id' => $locked->id,
            'card_amount' => 0,
            'cash_amount' => 0,
            'cheque_amount' => $amount,
            'note' => 'تخصیص خودکار چک بزرگ‌تر از فاکتور در فروش',
            'paid_at' => now(),
        ]);

        $purchase->unsetRelation('debtPayments');
        $remainingAfter = round($purchase->outstandingDebtAmount(), 2);
        $fullySettled = $remainingAfter <= 0.02;
        $purchase->update([
            'is_debt_settled' => $fullySettled,
            'debt_settled_at' => $fullySettled ? now() : $purchase->debt_settled_at,
            'debt_settlement_note' => $purchase->debt_settlement_note ?: 'تسویه با چک بزرگ‌تر از فاکتور',
        ]);

        AccountingSalePoster::postDebtPayment($payment->fresh());
    }

    /**
     * ایجاد قسط‌ها برای خرید اقساطی
     * قسط اول: یک سوم مبلغ کل (نقد)
     * بقیه اقساط: تقسیم مبلغ باقیمانده با سود
     * 
     * @param Purchase $purchase
     * @param int $installmentCount تعداد کل اقساط
     * @param float $installmentAmount مبلغ هر قسط باقیمانده (بعد از قسط اول)
     * @param float $totalAmount مبلغ کل با سود
     */
    private function createInstallments(Purchase $purchase, int $installmentCount, float $installmentAmount, float $totalAmount)
    {
        $installments = [];
        $today = Jalalian::now();
        $baseDate = $today->toCarbon();
        
        // یک سوم مبلغ کل (قسط اول - نقد)
        $firstInstallmentAmount = $this->roundToThreeZeroEnding($totalAmount / 3);
        
        // تعداد ماه‌های باقیمانده
        $remainingMonths = $installmentCount - 1;
        
        // مبلغ کل باقیمانده با سود
        $remainingAmountWithInterest = $installmentAmount * $remainingMonths;
        
        // محاسبه تفاوت برای اضافه کردن به آخرین قسط
        $expectedTotal = $firstInstallmentAmount + $remainingAmountWithInterest;
        $difference = $totalAmount - $expectedTotal;
        
        for ($i = 1; $i <= $installmentCount; $i++) {
            if ($i === 1) {
                // قسط اول: یک سوم نقد
                $dueDate = $baseDate->toDateString();
                $isPaid = true;
                $paidAt = now();
                $amount = $firstInstallmentAmount;
            } else {
                // بقیه اقساط
                $dueDate = $baseDate->copy()->addMonths($i - 1)->toDateString();
                $isPaid = false;
                $paidAt = null;
                
                $amount = $installmentAmount;
                // اگر آخرین قسط است و تفاوتی وجود دارد، اضافه کن
                if ($i === $installmentCount && abs($difference) > 0.01) {
                    $amount += $difference;
                }
            }
            
            // رند کردن مبلغ قسط به عددی که سه رقم آخرش 0 باشد
            $amount = $this->roundToThreeZeroEnding($amount);
            
            $installments[] = [
                'purchase_id' => $purchase->id,
                'installment_number' => $i,
                'amount' => $amount,
                'due_date' => $dueDate,
                'is_paid' => $isPaid,
                'paid_at' => $paidAt,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        
        Installment::insert($installments);
    }

    /**
     * برگشت یک محصول از یک خرید
     * محصول از لیست خرید حذف شده و موجودی برگردانده می‌شود
     * 
     * @param Purchase $purchase
     * @param PurchasedProduct $purchasedProduct
     * @return \Illuminate\Http\Response
     */
    public function returnItem(Request $request, Purchase $purchase, PurchasedProduct $purchasedProduct)
    {
        $request->validate([
            'quantity' => 'sometimes|numeric|min:0.001',
            'notes' => 'nullable|string|max:2000',
            'phone' => 'nullable|string|max:20',
            'card_refund_destination' => 'nullable|string|in:'.implode(',', \App\Services\PurchaseItemReturnService::cardRefundDestinations()),
            'shop_account_id' => 'nullable|integer|min:1',
            'cheque_refund_paid' => 'sometimes|boolean',
        ]);

        $product = $purchasedProduct->product;
        $unitType = $product instanceof Product
            ? ($product->unit_type ?? Product::UNIT_PIECE)
            : Product::UNIT_KG;
        if (! $product && ! $purchasedProduct->produced_good_id && ! $purchasedProduct->raw_material_id) {
            return response(['error' => 'محصول یافت نشد'], 404);
        }
        $lineQuantity = ProductQuantityTools::normalize($purchasedProduct->quantity, $unitType);
        $returnQty = $request->has('quantity')
            ? ProductQuantityTools::normalize($request->input('quantity'), $unitType)
            : $lineQuantity;

        if ($error = ProductQuantityTools::validateReturnQuantity($returnQty, $lineQuantity, $unitType)) {
            return response(['error' => $error], 422);
        }

        $userName = null;
        $staffAtelierId = $this->staffShopAtelierId($request);
        if ($staffAtelierId !== null) {
            $user = $this->requireStaffShopUser($request);
            $userName = $user->shopDisplayName() ?: null;
            if ($purchase->atelier_id !== null && (int) $purchase->atelier_id !== (int) $staffAtelierId) {
                return response(['error' => 'این فاکتور متعلق به فروشگاه شما نیست'], 403);
            }
        }

        $refundOptions = [
            'card_refund_destination' => $request->input(
                'card_refund_destination',
                \App\Services\PurchaseItemReturnService::CARD_REFUND_CUSTOMER_CREDIT
            ),
            'shop_account_id' => $request->input('shop_account_id'),
            'cheque_refund_paid' => $request->boolean('cheque_refund_paid'),
        ];

        try {
            $result = \App\Services\PurchaseItemReturnService::processReturn(
                $purchase,
                $purchasedProduct,
                $returnQty,
                $userName,
                $request->input('notes'),
                $request->input('phone'),
                true,
                $refundOptions
            );
        } catch (\InvalidArgumentException $e) {
            return response(['error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
        }

        $purchasePayload = $result['purchase'] ?? $purchase;
        if ($purchasePayload instanceof Purchase) {
            $purchasePayload = PurchaseHistoryEnricher::enrichArray(
                $purchasePayload->load([
                    'purchasedProducts.product',
                    'purchasedProducts.producedGood',
                    'purchasedProducts.rawMaterial',
                ])->toArray(),
                PurchaseHistoryEnricher::returnsForPurchaseIds([(int) $purchasePayload->id])
                    ->get((int) $purchasePayload->id, collect())
            );
        }

        return response([
            'message' => 'محصول با موفقیت برگشت داده شد.',
            'returned_item' => $result['returned_item'],
            'row' => $result['row'],
            'phone' => $result['phone'] ?? $purchase->phone,
            'customer_credit' => $result['customer_credit'] ?? null,
            'credit_refunded' => $result['returned_item']['credit_refunded'] ?? null,
            'cash_refunded' => $result['returned_item']['cash_refunded'] ?? null,
            'card_refunded' => $result['returned_item']['card_refunded'] ?? null,
            'cheque_bank_refunded' => $result['returned_item']['cheque_bank_refunded'] ?? 0,
            'card_refund_destination' => $result['returned_item']['card_refund_destination'] ?? null,
            'purchase' => $purchasePayload,
        ], 200);
    }

    /**
     * برگشت کامل یک خرید (همه اقلام باقی‌مانده).
     * POST /api/purchased-products/{purchase}/return
     */
    /**
     * گزینه‌های مقصد مبلغ کارت در برگشت (کارتخوانِ روزِ تطبیق‌نخوردهٔ فاکتور).
     * GET /api/purchased-products/{purchase}/return-options
     */
    public function returnOptions(Request $request, Purchase $purchase)
    {
        $staffAtelierId = $this->staffShopAtelierId($request);
        if ($staffAtelierId === null) {
            return response(['error' => 'فقط پرسنل فروشگاه به این اطلاعات دسترسی دارند'], 403);
        }
        $purchaseAtelierId = \App\Services\PurchaseItemReturnService::purchaseAtelierId($purchase);
        if ($purchaseAtelierId !== (int) $staffAtelierId) {
            return response(['error' => 'این فاکتور متعلق به فروشگاه شما نیست'], 403);
        }

        return response([
            'cheque_refund' => \App\Services\PurchaseItemReturnService::chequeRefundPreview($purchase),
            'pos_terminal' => \App\Services\PurchaseItemReturnService::posTerminalRefundAvailability($purchase, $purchaseAtelierId),
        ], 200);
    }

    public function returnPurchase(Request $request, Purchase $purchase)
    {
        $request->validate([
            'notes' => 'nullable|string|max:2000',
            'phone' => 'nullable|string|max:20',
            'card_refund_destination' => 'nullable|string|in:'.implode(',', \App\Services\PurchaseItemReturnService::cardRefundDestinations()),
            'shop_account_id' => 'nullable|integer|min:1',
            'cheque_refund_paid' => 'sometimes|boolean',
        ]);

        $userName = null;
        $staffAtelierId = $this->staffShopAtelierId($request);
        if ($staffAtelierId !== null) {
            $user = $this->requireStaffShopUser($request);
            $userName = $user->shopDisplayName() ?: null;
            if ($purchase->atelier_id !== null && (int) $purchase->atelier_id !== (int) $staffAtelierId) {
                return response(['error' => 'این فاکتور متعلق به فروشگاه شما نیست'], 403);
            }
        }

        $refundOptions = [
            'card_refund_destination' => $request->input(
                'card_refund_destination',
                \App\Services\PurchaseItemReturnService::CARD_REFUND_CUSTOMER_CREDIT
            ),
            'shop_account_id' => $request->input('shop_account_id'),
            'cheque_refund_paid' => $request->boolean('cheque_refund_paid'),
        ];

        try {
            $result = \App\Services\PurchaseItemReturnService::processFullReturn(
                $purchase,
                $request->input('phone'),
                $userName,
                $request->input('notes'),
                $refundOptions
            );
        } catch (\InvalidArgumentException $e) {
            return response(['error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
        }

        $purchasePayload = $result['purchase'] ?? null;
        if ($purchasePayload instanceof Purchase) {
            $purchasePayload = PurchaseHistoryEnricher::enrichArray(
                $purchasePayload->load([
                    'purchasedProducts.product',
                    'purchasedProducts.producedGood',
                    'purchasedProducts.rawMaterial',
                ])->toArray(),
                PurchaseHistoryEnricher::returnsForPurchaseIds([(int) $purchasePayload->id])
                    ->get((int) $purchasePayload->id, collect())
            );
        }

        return response([
            'message' => 'خرید به‌طور کامل برگشت داده شد.',
            'full_return' => true,
            'returned_items' => $result['returned_items'],
            'rows' => $result['rows'],
            'credit_refunded' => $result['credit_refunded'],
            'credit_earned_reversed' => $result['credit_earned_reversed'],
            'cash_refunded' => $result['cash_refunded'] ?? null,
            'card_refunded' => $result['card_refunded'] ?? null,
            'cheque_bank_refunded' => $result['cheque_bank_refunded'] ?? 0,
            'card_refund_destination' => $result['card_refund_destination'] ?? null,
            'phone' => $result['phone'],
            'customer_credit' => $result['customer_credit'],
            'purchase' => $purchasePayload,
        ], 200);
    }

    /**
     * دریافت اعتبار کاربر بر اساس شماره تلفن
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getCreditByPhone(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        \App\Models\Setting::setShopContext($atelierId);

        $request->validate([
            'phone' => 'required|string|digits:11',
        ]);

        $phone = $request->input('phone');
        $userShiksho = UserShiksho::where('phone', $phone)
            ->where('atelier_id', $atelierId)
            ->first();

        $credit = 0;
        $name = null;
        if ($userShiksho) {
            \App\Services\UserCreditGrantService::expireLapsedForUser($userShiksho);
            $userShiksho->refresh();
            $credit = $userShiksho->credit;
            if (Schema::hasColumn('user_shiksho', 'name')) {
                $trimmed = trim((string) ($userShiksho->name ?? ''));
                $name = $trimmed !== '' ? $trimmed : null;
            }
        }

        return response([
            'phone' => $phone,
            'use_credit' => $credit,
            'credit' => $credit,
            'name' => $name,
            'customer_name' => $name,
        ], 200);
    }

    /**
     * دریافت اعتبار و سقف خرید اقساطی کاربر
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getInstallmentCredit(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        \App\Models\Setting::setShopContext($atelierId);

        $request->validate([
            'phone' => 'required|string|digits:11',
        ]);

        $phone = $request->input('phone');
        $userShiksho = UserShiksho::where('phone', $phone)
            ->where('atelier_id', $atelierId)
            ->first();

        $installmentCredit = $userShiksho ? (float) $userShiksho->installment_credit : 0;
        
        // سقف خرید اقساطی همان اعتبار اقساطی کاربر است
        $installmentLimit = $installmentCredit;

        return response([
            'phone' => $phone,
            'installment_credit' => $installmentCredit,
            'installment_limit' => $installmentLimit,
            'can_buy_installment' => $installmentCredit > 0,
        ], 200);
    }

    /**
     * محاسبه مبلغ اقساط بر اساس مبلغ خرید و تعداد ماه‌ها
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function calculateInstallments(Request $request)
    {
        $atelierId = $this->resolveAtelierIdForCalculateInstallments($request);
        \App\Models\Setting::setShopContext($atelierId);

        $validated = $request->validate([
            'total_amount' => 'required|numeric|min:0',
            'installment_count' => 'required|integer|min:2|max:24',
            'phone' => 'nullable|string|digits:11',
        ]);

        $totalAmount = (float) $validated['total_amount'];
        $installmentCount = (int) $validated['installment_count'];
        $phone = $validated['phone'] ?? null;

        $monthlyInterestRate = (float) \App\Models\Setting::get('installment_monthly_interest_rate', 0);
        $installmentAmount = 0.0;
        
        // یک سوم مبلغ به صورت نقد (قسط اول)
        $firstInstallmentAmount = $this->roundToThreeZeroEnding($totalAmount / 3);
        
        // بقیه مبلغ (دو سوم)
        $remainingAmount = $totalAmount - $firstInstallmentAmount;
        
        // تعداد ماه‌های باقیمانده (بعد از قسط اول)
        $remainingMonths = $installmentCount - 1;
        
        $finalTotalAmount = $totalAmount;
        $totalInterest = 0;
        $installmentDetails = [];

        if ($monthlyInterestRate > 0 && $remainingMonths > 0) {
            // محاسبه سود: مبلغ باقیمانده × نرخ سود × تعداد ماه‌های باقیمانده
            $totalInterest = $remainingAmount * ($monthlyInterestRate / 100) * $remainingMonths;
            
            // مبلغ کل با سود = مبلغ باقیمانده + سود
            $remainingAmountWithInterest = $remainingAmount + $totalInterest;
            
            // مبلغ کل نهایی = قسط اول + بقیه با سود
            $finalTotalAmount = $this->roundToThreeZeroEnding($firstInstallmentAmount + $remainingAmountWithInterest);
            
            // مبلغ هر قسط باقیمانده
            $installmentAmount = $this->roundToThreeZeroEnding($remainingAmountWithInterest / $remainingMonths);
            
            // جزئیات قسط اول
            $installmentDetails[] = [
                'month' => 1,
                'remaining_amount' => $totalAmount,
                'interest' => 0,
                'base_payment' => $firstInstallmentAmount,
                'payment_type' => 'cash',
            ];
            
            // جزئیات بقیه اقساط
            for ($month = 2; $month <= $installmentCount; $month++) {
                $installmentDetails[] = [
                    'month' => $month,
                    'remaining_amount' => $this->roundToThreeZeroEnding($remainingAmountWithInterest - ($installmentAmount * ($month - 2))),
                    'interest' => $this->roundToThreeZeroEnding($totalInterest / $remainingMonths),
                    'base_payment' => $installmentAmount,
                    'payment_type' => 'installment',
                ];
            }
        } else {
            // بدون سود
            $finalTotalAmount = $this->roundToThreeZeroEnding($totalAmount);
            
            // مبلغ هر قسط باقیمانده
            $installmentAmount = $this->roundToThreeZeroEnding($remainingAmount / $remainingMonths);
            
            // جزئیات قسط اول
            $installmentDetails[] = [
                'month' => 1,
                'remaining_amount' => $totalAmount,
                'interest' => 0,
                'base_payment' => $firstInstallmentAmount,
                'payment_type' => 'cash',
            ];
            
            // جزئیات بقیه اقساط
            for ($month = 2; $month <= $installmentCount; $month++) {
                $installmentDetails[] = [
                    'month' => $month,
                    'remaining_amount' => $this->roundToThreeZeroEnding($remainingAmount - ($installmentAmount * ($month - 2))),
                    'interest' => 0,
                    'base_payment' => $installmentAmount,
                    'payment_type' => 'installment',
                ];
            }
        }

        // چک اعتبار اقساطی در صورت وجود شماره تلفن
        $userInstallmentCredit = null;
        $hasEnoughCredit = null;
        $creditShortage = null;
        
        if ($phone) {
            $userShiksho = UserShiksho::where('phone', $phone)
                ->where('atelier_id', $atelierId)
                ->first();
            $userInstallmentCredit = $userShiksho ? (float) $userShiksho->installment_credit : 0;
            
            $paidNow = $this->roundToThreeZeroEnding($finalTotalAmount / 3);
            $reserveNeeded = max(0, round($finalTotalAmount - $paidNow, 2));
            $hasEnoughCredit = $userInstallmentCredit + 0.001 >= $reserveNeeded;
            
            if (!$hasEnoughCredit) {
                $creditShortage = $this->roundToThreeZeroEnding($reserveNeeded - $userInstallmentCredit);
            }
        }

        $response = [
            'atelier_id' => $atelierId,
            'total_amount' => $this->roundToThreeZeroEnding($totalAmount),
            'installment_count' => $installmentCount,
            'monthly_interest_rate' => $monthlyInterestRate,
            'total_interest' => $this->roundToThreeZeroEnding($totalInterest),
            'final_total_amount' => $finalTotalAmount,
            'installment_amount' => $this->roundToThreeZeroEnding($installmentAmount),
            'installment_details' => $installmentDetails,
        ];

        // اضافه کردن اطلاعات اعتبار اقساطی در صورت وجود شماره تلفن
        if ($phone !== null) {
            $response['phone'] = $phone;
            $response['user_installment_credit'] = $this->roundToThreeZeroEnding($userInstallmentCredit);
            $response['has_enough_credit'] = $hasEnoughCredit;
            
            if (!$hasEnoughCredit) {
                $response['credit_shortage'] = $creditShortage;
                $response['error'] = 'اعتبار اقساطی کاربر کافی نیست. اعتبار مورد نیاز: ' . number_format($reserveNeeded, 0) . ' تومان، اعتبار موجود: ' . number_format($userInstallmentCredit, 0) . ' تومان';
            }
        }

        if ($phone && $hasEnoughCredit === false) {
            return response()->json($response, 400);
        }

        return response()->json($response, 200);
    }

    /**
     * فروشگاه برای محاسبه اقساط: از کاربر لاگین، یا atelier_id در body (اگر توکن در هدر نرسد).
     */
    private function resolveAtelierIdForCalculateInstallments(Request $request): int
    {
        $requestedAtelierId = $this->parseRequestedAtelierId($request);
        $actor = $this->shopRequestActor($request);

        if ($actor instanceof \App\Models\User) {
            $freshAtelierId = \App\Models\User::where('id', $actor->id)->value('atelier_id');
            if ($freshAtelierId) {
                return (int) $freshAtelierId;
            }
            if ($requestedAtelierId !== null && \App\Models\Atelier::where('id', $requestedAtelierId)->exists()) {
                return $requestedAtelierId;
            }
        }

        if ($requestedAtelierId !== null && \App\Models\Atelier::where('id', $requestedAtelierId)->exists()) {
            return $requestedAtelierId;
        }

        return $this->shopAtelierIdOrAbort($request);
    }
}
