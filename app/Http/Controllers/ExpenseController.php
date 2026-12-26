<?php

namespace App\Http\Controllers;

use App\Models\AccountingAccount;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\Invoice;
use App\Models\ManualTrade;
use App\Services\AccountingDocumentPoster;
use App\Services\ChartOfAccountsSeeder;
use App\Services\CustomerCreditExpenseService;
use App\Services\DocumentKindTransferService;
use App\Services\DocumentPaymentService;
use App\Services\PurchaseVatService;
use App\Services\ShopBeneficiaryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use RuntimeException;

class ExpenseController extends Controller
{
    /**
     * نمایش لیست هزینه‌ها
     */
    public function index(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        CustomerCreditExpenseService::alignLoyaltyExpenses($atelierId);
        $query = Expense::where('atelier_id', $atelierId)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        if (\Illuminate\Support\Facades\Schema::hasColumn('expenses', 'accounting_account_id')) {
            $query->with('accountingAccount:id,code,name');
        }
        if ($this->supportsExpenseItems()) {
            $query->with(['items.accountingAccount:id,code,name']);
        }

        if ($this->supportsPaymentAccount('expenses')) {
            $query->with(['shopAccount', 'cheque']);

            // فیلتر بر اساس حساب برداشت (فروشگاه یا تنخواه)
            if ($request->filled('shop_account_id')) {
                $query->where('shop_account_id', (int) $request->input('shop_account_id'));
            }
        }

        if (DocumentPaymentService::supportsSplits()) {
            $query->with('payments.cheque');
        }

        if (ShopBeneficiaryService::supports('expenses')) {
            $query->with(['beneficiary:id,phone,name']);
            $beneficiaryId = $request->input('beneficiary_id');
            if ($beneficiaryId === null || $beneficiaryId === '') {
                $searchModel = json_decode($request->input('searchFilterModel'));
                if (is_object($searchModel) && isset($searchModel->beneficiary_id)) {
                    $beneficiaryId = $searchModel->beneficiary_id;
                }
            }
            if ($beneficiaryId !== null && $beneficiaryId !== '') {
                $query->where('beneficiary_id', (int) $beneficiaryId);
            }
        }

        if (DocumentPaymentService::supports(new Expense()) && $request->filled('payment_method')) {
            $method = DocumentPaymentService::normalizeMethod($request->input('payment_method'))
                ?: $request->input('payment_method');
            if (in_array($method, DocumentPaymentService::methods(), true)) {
                $query->where(function ($q) use ($method) {
                    $q->where('payment_method', $method);
                    if (DocumentPaymentService::supportsSplits() && $method !== DocumentPaymentService::METHOD_MIXED) {
                        $q->orWhereHas('payments', function ($p) use ($method) {
                            $p->where('method', $method);
                        });
                    }
                });
            }
        }
        if (DocumentPaymentService::supports(new Expense()) && $request->filled('payment_status') && in_array($request->input('payment_status'), ['paid', 'unpaid', 'partial'], true)) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if (CustomerCreditExpenseService::supports()) {
            $source = (string) $request->input('credit_source', 'none');
            if ($source === '' ) {
                $source = 'none';
            }
            if ($source === 'none' || $source === 'without_credit') {
                $query->whereNull('credit_source');
            } elseif (in_array($source, [
                CustomerCreditExpenseService::SOURCE_LOYALTY,
                CustomerCreditExpenseService::SOURCE_RETURN,
                CustomerCreditExpenseService::SOURCE_MANUAL,
            ], true)) {
                $query->where('credit_source', $source);
            }
        }

        // جستجو بر اساس searchFilterModel
        $searchDataModel = json_decode($request->input('searchFilterModel'));
        if ($searchDataModel) {
            $query->where(function($q) use ($searchDataModel) {
                if (is_object($searchDataModel)) {
                    // جستجو بر اساس عنوان هزینه
                    if (isset($searchDataModel->title)) {
                        $q->where('title', 'like', '%' . $searchDataModel->title . '%');
                        if ($this->supportsExpenseItems()) {
                            $q->orWhereHas('items', function ($iq) use ($searchDataModel) {
                                $iq->where('title', 'like', '%'.$searchDataModel->title.'%');
                            });
                        }
                    }
                    // جستجو بر اساس نوع هزینه
                    if (isset($searchDataModel->type)) {
                        $q->orWhere('type', $searchDataModel->type);
                    }
                    // جستجو بر اساس نام کاربر
                    if (isset($searchDataModel->user_name)) {
                        $q->orWhere('user_name', 'like', '%' . $searchDataModel->user_name . '%');
                    }
                } else if (is_string($searchDataModel)) {
                    // اگر یک رشته ساده بود، در عنوان و نام کاربر جستجو می‌کند
                    $q->where('title', 'like', '%' . $searchDataModel . '%')
                      ->orWhere('user_name', 'like', '%' . $searchDataModel . '%');
                }
            });
        }

        // فیلتر type (مستقل از searchFilterModel)
        if ($request->has('type') && in_array($request->input('type'), ['جاری', 'سرمایه'])) {
            $query->where('type', $request->input('type'));
        }

        // فیلتر user_name (مستقل از searchFilterModel)
        if ($request->has('user_name')) {
            $query->where('user_name', 'like', '%' . $request->input('user_name') . '%');
        }

        // فیلتر تاریخ
        if ($request->has('filter')) {
            if ($request->filter === 'today') {
                $query->whereDate('date', Carbon::today());
            } elseif ($request->filter === 'week') {
                // فیلتر هفته شمسی (شنبه تا جمعه)
                $now = Jalalian::now();
                $dayOfWeek = $now->getDayOfWeek(); // 0 = شنبه, 6 = جمعه
                $startOfWeekJalali = Jalalian::now()->subDays($dayOfWeek);
                $endOfWeekJalali = Jalalian::now()->addDays(6 - $dayOfWeek);
                $startOfWeek = $startOfWeekJalali->toCarbon()->startOfDay();
                $endOfWeek = $endOfWeekJalali->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfWeek, $endOfWeek]);
            } elseif ($request->filter === 'month') {
                // فیلتر ماه شمسی
                $now = Jalalian::now();
                $year = $now->getYear();
                $month = $now->getMonth();
                $startOfMonthJalali = new Jalalian($year, $month, 1);
                $startOfMonth = $startOfMonthJalali->toCarbon()->startOfDay();
                // محاسبه آخرین روز ماه شمسی: اضافه کردن یک ماه و کسر یک روز
                $endOfMonthJalali = (new Jalalian($year, $month, 1))->addMonths(1)->subDays(1);
                $endOfMonth = $endOfMonthJalali->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfMonth, $endOfMonth]);
            } elseif ($request->filter === 'year') {
                // فیلتر سال شمسی
                $now = Jalalian::now();
                $year = $now->getYear();
                // آخرین روز سال شمسی (29 اسفند)
                $startOfYear = (new Jalalian($year, 1, 1))->toCarbon()->startOfDay();
                $endOfYear = (new Jalalian($year, 12, 29))->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfYear, $endOfYear]);
            } elseif ($request->filter === 'range') {
                // فیلتر بازه تاریخ شمسی
                if ($request->has('from_date')) {
                    $fromDate = json_decode($request->input('from_date'));
                    $fromCarbon = (new Jalalian($fromDate->year, $fromDate->month, $fromDate->day))->toCarbon()->startOfDay();
                    $query->where('date', '>=', $fromCarbon);
                }
                if ($request->has('to_date')) {
                    $toDate = json_decode($request->input('to_date'));
                    $toCarbon = (new Jalalian($toDate->year, $toDate->month, $toDate->day))->toCarbon()->endOfDay();
                    $query->where('date', '<=', $toCarbon);
                }
            }
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));
        $expenses = $query->paginate($perPage, ['*'], 'page', $page);
        $expenses->getCollection()->transform(function (Expense $expense) {
            return $this->withAccount($expense);
        });

        return response($expenses, 200);
    }

    /**
     * افزودن هزینه جدید
     */
    public function store(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'ثبت هزینه فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        $this->mergeRequestPayload($request, [
            'amount', 'title', 'description', 'type', 'date', 'shop_account_id', 'payment_method', 'cheque', 'cheque_id',
            'payments', 'cash_amount', 'cheque_amount', 'credit_amount', 'beneficiary_id', 'user_shiksho_id',
            'accounting_account_id', 'items', 'discount_amount',
        ]);
        $paymentsRaw = $request->input('payments');
        if (is_string($paymentsRaw) && $paymentsRaw !== '') {
            $decoded = json_decode($paymentsRaw, true);
            if (is_array($decoded)) {
                $request->merge(['payments' => $decoded]);
            }
        }
        $this->decodeItemsPayload($request);

        $itemRows = $this->normalizedItemsFromRequest($request);
        if ($itemRows === null) {
            return response()->json(['message' => 'فرمت آیتم‌های هزینه نامعتبر است.'], 422);
        }
        $itemsSent = $this->itemsWereSent($request);

        $fields = $request->validate(array_merge([
            'amount' => ($itemsSent && $itemRows !== [] ? 'nullable' : 'required').'|numeric|min:0',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'type' => 'nullable|in:جاری,سرمایه',
            'date' => 'nullable',
            'accounting_account_id' => 'nullable|integer',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
        ], PurchaseVatService::requestRules(), $this->paymentAccountRules('expenses'), DocumentPaymentService::requestRules(), ShopBeneficiaryService::requestRules('expenses')));

        $accountLinkError = $this->applyExpenseAccount($atelierId, $fields);
        if ($accountLinkError) {
            return response()->json(['message' => $accountLinkError], 422);
        }
        $itemAccountError = $this->applyItemAccounts($atelierId, $itemRows);
        if ($itemAccountError) {
            return response()->json(['message' => $itemAccountError], 422);
        }
        if ($itemRows !== []) {
            $fields['amount'] = $this->sumItemTotals($itemRows);
            $fields = $this->applyItemHeaderTotals($fields, $itemRows);
        }

        $beneficiaryError = ShopBeneficiaryService::applyToFields($atelierId, $fields, false, 'expenses');
        if ($beneficiaryError) {
            return response()->json(['message' => $beneficiaryError], 422);
        }

        $accountError = $this->paymentAccountError($atelierId, $fields['shop_account_id'] ?? null);
        if ($accountError) {
            return response()->json(['message' => $accountError], 422);
        }

        $user = $this->shopRequestActor($request);
        if (! $user) {
            return response(['error' => 'کاربر احراز هویت نشده است'], 401);
        }

        $fields['user_name'] = $user instanceof \App\Models\User
            ? ($user->shopDisplayName() ?: trim($user->name.' '.$user->last_name))
            : trim($user->name.' '.$user->last_name);
        $fields['date'] = $this->resolveExpenseDate($request) ?: Carbon::now()->format('Y-m-d');
        if (!isset($fields['type']) || empty($fields['type'])) {
            $fields['type'] = 'جاری';
        }
        $fields['atelier_id'] = $atelierId;
        if (! Schema::hasColumn('expenses', 'description')) {
            unset($fields['description']);
        }
        if (! Schema::hasColumn('expenses', 'discount_amount')) {
            unset($fields['discount_amount']);
        }

        try {
            PurchaseVatService::applyToCreateFields($atelierId, $fields, 'expenses');
            $discount = Schema::hasColumn('expenses', 'discount_amount')
                ? round(max(0, (float) ($fields['discount_amount'] ?? 0)), 2)
                : 0.0;
            $payable = round(max(0, (float) $fields['amount'] + (float) ($fields['vat_amount'] ?? 0) - $discount), 2);
            $expense = DB::transaction(function () use ($fields, $atelierId, $request, $payable, $itemRows) {
                $paymentSource = $fields;
                $payment = DocumentPaymentService::resolveOnCreate(
                    $atelierId,
                    $fields,
                    $payable,
                    'expenses'
                );
                DocumentPaymentService::unsetPaymentRequestFields($fields);
                $fields = array_merge($fields, $payment);

                $expense = Expense::create($fields);
                $this->syncExpenseItems($expense, $itemRows);
                DocumentPaymentService::attachChequeFromRequest($expense, $paymentSource, $fields['user_name']);
                AccountingDocumentPoster::syncExpense($expense->fresh(['payments', 'accountingAccount', 'items']));

                return $expense;
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withAccount($expense->fresh(['shopAccount', 'cheque', 'accountingAccount'])), 201);
    }

    /**
     * نمایش جزئیات یک هزینه
     */
    public function show(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        return response($this->withAccount($expense), 200);
    }

    /**
     * ویرایش اطلاعات هزینه
     */
    public function update(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        $this->mergeRequestPayload($request, [
            'user_name', 'amount', 'title', 'description', 'type', 'date', 'shop_account_id', 'payment_method', 'cheque', 'cheque_id',
            'payments', 'cash_amount', 'cheque_amount', 'credit_amount', 'beneficiary_id', 'user_shiksho_id',
            'accounting_account_id', 'sync_items_account', 'vat_mode', 'vat_percent', 'vat_amount', 'items', 'discount_amount', 'settle_delta',
        ]);
        $paymentsRaw = $request->input('payments');
        if (is_string($paymentsRaw) && $paymentsRaw !== '') {
            $decoded = json_decode($paymentsRaw, true);
            if (is_array($decoded)) {
                $request->merge(['payments' => $decoded]);
            }
        }
        $this->decodeItemsPayload($request);

        if ($this->supportsExpenseItems()) {
            $expense->loadMissing('items');
        }
        $itemRows = $this->normalizedItemsFromRequest($request);
        if ($itemRows === null) {
            return response()->json(['message' => 'فرمت آیتم‌های هزینه نامعتبر است.'], 422);
        }
        $itemsSent = $this->itemsWereSent($request);

        $fields = $request->validate(array_merge([
            'user_name' => 'sometimes|required|string',
            'amount' => 'sometimes|nullable|numeric|min:0',
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'type' => 'sometimes|required|in:جاری,سرمایه',
            'date' => 'nullable',
            'accounting_account_id' => 'nullable|integer',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
        ], PurchaseVatService::requestRules(), $this->paymentAccountRules('expenses'), ShopBeneficiaryService::requestRules('expenses'), DocumentPaymentService::requestRules()));

        $resolvedDate = $this->resolveExpenseDate($request);
        if ($resolvedDate) {
            $fields['date'] = $resolvedDate;
        } else {
            unset($fields['date']);
        }

        $accountLinkError = $this->applyExpenseAccount((int) $expense->atelier_id, $fields);
        if ($accountLinkError) {
            return response()->json(['message' => $accountLinkError], 422);
        }
        $itemAccountError = $this->applyItemAccounts((int) $expense->atelier_id, $itemRows);
        if ($itemAccountError) {
            return response()->json(['message' => $itemAccountError], 422);
        }
        if ($itemsSent && $itemRows !== []) {
            $fields['amount'] = $this->sumItemTotals($itemRows);
            $fields = $this->applyItemHeaderTotals($fields, $itemRows);
        } elseif ($itemsSent && $itemRows === [] && $expense->hasLineItems()) {
            // برگشت به هزینه کلی: مبلغ باید جدا ارسال شود
            if (! array_key_exists('amount', $fields) || $fields['amount'] === null || $fields['amount'] === '') {
                return response()->json(['message' => 'برای هزینه کلی مبلغ را وارد کنید.'], 422);
            }
        } elseif ($expense->hasLineItems() && array_key_exists('amount', $fields)) {
            unset($fields['amount']);
        }
        if (! Schema::hasColumn('expenses', 'description')) {
            unset($fields['description']);
        }
        if (! Schema::hasColumn('expenses', 'discount_amount')) {
            unset($fields['discount_amount']);
        }

        $beneficiaryError = ShopBeneficiaryService::applyToFields((int) $expense->atelier_id, $fields, true, 'expenses');
        if ($beneficiaryError) {
            return response()->json(['message' => $beneficiaryError], 422);
        }

        if (array_key_exists('shop_account_id', $fields)) {
            $accountError = $this->paymentAccountError((int) $expense->atelier_id, $fields['shop_account_id']);
            if ($accountError) {
                return response()->json(['message' => $accountError], 422);
            }
        }

        try {
            $newAmount = (float) ($fields['amount'] ?? $expense->amount);
            if ($itemsSent && $itemRows !== []) {
                $newAmount = $this->sumItemTotals($itemRows);
            } elseif (! $itemsSent && $expense->hasLineItems()) {
                $newAmount = $expense->itemsSum();
            }
            $vatFields = array_merge([
                'vat_mode' => $expense->vat_mode ?? PurchaseVatService::MODE_NONE,
                'vat_percent' => $expense->vat_percent,
                'vat_amount' => $expense->vat_amount,
            ], array_intersect_key($fields, array_flip(['vat_mode', 'vat_percent', 'vat_amount'])));
            $vatNorm = PurchaseVatService::normalize((int) $expense->atelier_id, $newAmount, $vatFields, 'expenses');
            $fields['vat_mode'] = $vatNorm['vat_mode'];
            $fields['vat_percent'] = $vatNorm['vat_percent'];
            $fields['vat_amount'] = $vatNorm['vat_amount'];
            $discount = Schema::hasColumn('expenses', 'discount_amount')
                ? round(max(0, (float) ($fields['discount_amount'] ?? $expense->discount_amount ?? 0)), 2)
                : 0.0;
            if (Schema::hasColumn('expenses', 'discount_amount')) {
                $fields['discount_amount'] = $discount;
            }
            $newPayable = round(max(0, $newAmount + (float) $vatNorm['vat_amount'] - $discount), 2);
            $oldPayable = PurchaseVatService::payableAmount($expense);
            $payableDelta = round($newPayable - $oldPayable, 2);
            $paymentsReplaced = DocumentPaymentService::requestReplacesSplits($request, $expense);
            if ($payableDelta > 0.01 && DocumentPaymentService::requestSettlesPayableDelta($request)) {
                $splits = DocumentPaymentService::splitsFromFields($fields, $payableDelta, $expense);
                DocumentPaymentService::assertAccountSplits((int) $expense->atelier_id, $splits, $expense);
            } elseif (
                abs($newPayable - $oldPayable) > 0.01
                && ($expense->payment_method === DocumentPaymentService::METHOD_MIXED)
                && ! $paymentsReplaced
                && ! DocumentPaymentService::requestHasPaymentSplits($request)
                && ! DocumentPaymentService::requestSettlesPayableDelta($request)
            ) {
                throw new RuntimeException('مبلغ هزینه عوض شد؛ سهم نقد، چک و نسیه را دوباره ارسال کنید.');
            }
            if ($paymentsReplaced) {
                $splits = DocumentPaymentService::splitsFromFields($fields, $newPayable, $expense);
                DocumentPaymentService::assertAccountSplits((int) $expense->atelier_id, $splits, $expense);
            } else {
                $accountId = $fields['shop_account_id'] ?? $expense->shop_account_id;
                $settled = $accountId
                    ? DocumentPaymentService::settledAmountOnAccount($expense, (int) $expense->shop_account_id)
                    : 0.0;
                if ($accountId && $settled > 0) {
                    DocumentPaymentService::assertCanDebit(
                        (int) $expense->atelier_id,
                        (int) $accountId,
                        $settled,
                        $expense
                    );
                }
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            DB::transaction(function () use ($expense, $fields, $request, $itemRows, $itemsSent) {
                $oldPayable = PurchaseVatService::payableAmount($expense);
                $settleDelta = DocumentPaymentService::requestSettlesPayableDelta($request);
                $paymentsReplaced = ! $settleDelta && DocumentPaymentService::requestReplacesSplits($request, $expense);
                $paymentSource = ($paymentsReplaced || $settleDelta) ? $fields : null;
                $nextAccountId = $fields['shop_account_id'] ?? null;
                $previousAccountId = $expense->shop_account_id;
                $previousAccountingAccountId = (int) ($expense->accounting_account_id ?? 0);
                $nextAccountingAccountId = array_key_exists('accounting_account_id', $fields)
                    ? (int) ($fields['accounting_account_id'] ?? 0)
                    : 0;
                $shouldSyncItemAccounts = ! $itemsSent
                    && $this->supportsExpenseItems()
                    && $nextAccountingAccountId > 0
                    && (
                        $nextAccountingAccountId !== $previousAccountingAccountId
                        || $request->boolean('sync_items_account')
                    );
                DocumentPaymentService::unsetPaymentRequestFields($fields);
                unset($fields['settle_delta'], $fields['items'], $fields['sync_items_account']);
                if ($paymentSource) {
                    AccountingDocumentPoster::reverseExpense($expense);
                }
                $expense->update($fields);
                if ($itemsSent) {
                    $this->syncExpenseItems($expense, $itemRows);
                    if ($itemRows !== []) {
                        $expense->update(['amount' => $expense->fresh()->itemsSum()]);
                    }
                } elseif ($shouldSyncItemAccounts) {
                    $expense->items()->update([
                        'accounting_account_id' => $nextAccountingAccountId,
                    ]);
                }
                $freshExpense = $expense->fresh(['payments']);
                $newPayable = PurchaseVatService::payableAmount($freshExpense);
                $payableDelta = round($newPayable - $oldPayable, 2);
                if ($payableDelta > 0.01 && $settleDelta && $paymentSource) {
                    DocumentPaymentService::appendPayableIncrease(
                        $freshExpense,
                        $paymentSource,
                        $payableDelta,
                        (string) $expense->user_name
                    );
                } elseif ($payableDelta < -0.01) {
                    DocumentPaymentService::reducePayableToDocumentAmount($freshExpense);
                } elseif ($paymentSource && ! $settleDelta) {
                    DocumentPaymentService::replaceSplits($freshExpense, $paymentSource, (string) $expense->user_name);
                } else {
                    if ($nextAccountId && (int) $nextAccountId !== (int) $previousAccountId) {
                        DocumentPaymentService::syncSettledAccount($expense->fresh(['payments']), $nextAccountId);
                    }
                    DocumentPaymentService::alignSplitsToDocumentAmount($expense->fresh(['payments']), true);
                }
                DocumentPaymentService::assertSplitsMatchDocument($expense->fresh(['payments']));
                AccountingDocumentPoster::syncExpense($expense->fresh(['payments', 'items']));
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withAccount($expense->fresh()), 200);
    }

    /**
     * حذف هزینه
     */
    public function destroy(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        $clearedCheque = \App\Models\Cheque::query()
            ->where('expense_id', $expense->id)
            ->where('status', \App\Models\Cheque::STATUS_CLEARED)
            ->exists();
        if ($clearedCheque || ($expense->cheque && $expense->cheque->status === \App\Models\Cheque::STATUS_CLEARED)) {
            return response()->json([
                'message' => 'این هزینه با چک وصول‌شده ثبت شده و قابل حذف نیست.',
            ], 422);
        }

        $pendingCheques = \App\Models\Cheque::query()
            ->where('expense_id', $expense->id)
            ->where('status', \App\Models\Cheque::STATUS_PENDING)
            ->get();
        foreach ($pendingCheques as $cheque) {
            $cheque->update(['status' => \App\Models\Cheque::STATUS_CANCELLED, 'expense_id' => null]);
        }

        $expense->loadMissing('payments');
        AccountingDocumentPoster::reverseExpense($expense);
        if ($this->supportsExpenseItems()) {
            $expense->items()->delete();
        }
        $expense->delete();
        return response(['message' => 'هزینه با موفقیت حذف شد'], 200);
    }

    /**
     * تسویه نسیه/چک از حساب — فقط اگر موجودی کافی باشد.
     * POST /api/expenses/{expense}/settle  { "shop_account_id": 1 }
     */
    public function settle(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        $fields = $request->validate([
            'shop_account_id' => 'required|integer|exists:shop_accounts,id',
            'amount' => 'nullable|numeric|min:0.01',
            'settlement_batch_id' => 'nullable|string|max:36',
        ]);

        $accountError = $this->paymentAccountError((int) $expense->atelier_id, $fields['shop_account_id']);
        if ($accountError) {
            return response()->json(['message' => $accountError], 422);
        }

        try {
            $expense = DocumentPaymentService::settle(
                $expense,
                (int) $fields['shop_account_id'],
                isset($fields['amount']) ? (float) $fields['amount'] : null,
                true,
                $fields['settlement_batch_id'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withAccount($expense), 200);
    }

    /**
     * مصرف اعتبار ظهرنویسی / پیش‌پرداخت ذینفع روی نسیهٔ هزینه.
     * POST /api/expenses/{expense}/apply-advance
     */
    public function applyAdvance(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        $fields = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        try {
            $result = \App\Services\BeneficiaryAdvanceService::applyToDocument(
                $expense,
                isset($fields['amount']) ? (float) $fields['amount'] : null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'اعتبار ظهرنویسی به مبلغ '.number_format($result['applied']).' تومان روی هزینه مصرف شد.',
            'applied' => $result['applied'],
            'expense' => $this->withAccount($expense->fresh()),
        ], 200);
    }

    /**
     * انتقال هزینه به فاکتور خرید
     * POST /api/expenses/{expense}/convert-to-invoice
     */
    public function convertToInvoice(Request $request, Expense $expense)
    {
        $this->assertModelBelongsToStaffAtelier($request, $expense);

        try {
            $invoice = (new DocumentKindTransferService())->expenseToInvoice($expense);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'هزینه به فاکتور خرید منتقل شد.',
            'invoice' => $invoice,
        ], 200);
    }

    protected function withAccount(Expense $expense): Expense
    {
        $expense->loadMissing(['shopAccount', 'cheque']);
        if (\Illuminate\Support\Facades\Schema::hasColumn('expenses', 'accounting_account_id')) {
            $expense->loadMissing('accountingAccount:id,code,name');
        }
        if ($this->supportsExpenseItems()) {
            $expense->loadMissing(['items.accountingAccount:id,code,name']);
        }
        if (DocumentPaymentService::supportsSplits()) {
            $expense->loadMissing(['payments.cheque', 'payments.shopAccount']);
        }

        DocumentPaymentService::alignSplitsToDocumentAmount($expense);
        $expense->loadMissing(['payments.cheque', 'payments.shopAccount']);

        $expense = ShopBeneficiaryService::attachTo($this->attachPaymentAccount($expense));
        $expense->setAttribute('payment_breakdown', DocumentPaymentService::breakdown($expense));
        if ($expense->beneficiary_id) {
            $expense->setAttribute(
                'beneficiary_advance_available',
                \App\Services\BeneficiaryAdvanceService::availableBalance(
                    (int) $expense->atelier_id,
                    (int) $expense->beneficiary_id
                )
            );
        }

        return $expense;
    }

    protected function resolveExpenseDate(Request $request): ?string
    {
        $fromParts = DocumentPaymentService::parseJalaliDate($request->input('date'));
        if ($fromParts) {
            return $fromParts;
        }

        $raw = $request->input('date');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $raw = str_replace(['\\', '-'], '/', trim($raw));
        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $raw, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        if ($year > 1600) {
            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }

        try {
            return (new Jalalian($year, $month, $day))->toCarbon()->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * وصل اختیاری هزینه به یک حساب نهایی درخت. خرید کالا پذیرفته نمی‌شود.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function applyExpenseAccount(int $atelierId, array &$fields): ?string
    {
        if (! array_key_exists('accounting_account_id', $fields)) {
            return null;
        }

        $raw = $fields['accounting_account_id'];
        if ($raw === null || $raw === '' || $raw === false) {
            $fields['accounting_account_id'] = null;

            return null;
        }

        if (! Schema::hasColumn('expenses', 'accounting_account_id')) {
            return 'ستون حساب درخت روی جدول هزینه فعال نیست. فایل SQL مربوط به accounting_account_id را اجرا کنید.';
        }

        $id = (int) $raw;
        if ($id <= 0) {
            $fields['accounting_account_id'] = null;

            return null;
        }

        $allowed = ChartOfAccountsSeeder::expenseLinkableAccounts($atelierId)
            ->pluck('id')
            ->map(fn ($rowId) => (int) $rowId)
            ->all();
        if (! in_array($id, $allowed, true)) {
            return 'این حساب برای ثبت هزینه قابل استفاده نیست.';
        }

        $fields['accounting_account_id'] = $id;

        return null;
    }

    /**
     * گزارش هزینه به تفکیک دسته‌بندی (درخت حساب).
     * پیش‌فرض بازه: ماه جاری شمسی.
     * با account_id هزینه‌های همان گره و زیرشاخه‌ها برمی‌گردد.
     */
    public function byCategory(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        CustomerCreditExpenseService::alignLoyaltyExpenses($atelierId);

        if (! AccountingAccount::tableReady()) {
            return response([
                'tree' => [],
                'total_amount' => 0,
                'total_count' => 0,
                'items' => [],
                'selected_account' => null,
                'meta' => [
                    'atelier_id' => $atelierId,
                    'filter' => $request->input('filter', 'month'),
                    'accounting_ready' => false,
                ],
            ], 200);
        }

        ChartOfAccountsSeeder::ensureForAtelier($atelierId);

        // همهٔ انواع هزینه (جاری + سرمایه)؛ سرمایه زیر CODE_CAPEX در درخت می‌آید
        $query = Expense::where('atelier_id', $atelierId);
        $query = CustomerCreditExpenseService::excludeFromTotals($query);

        if (! $request->has('filter')) {
            $request->merge(['filter' => 'month']);
        }
        $this->applyExpenseDateFilter($query, $request);

        if (Schema::hasColumn('expenses', 'accounting_account_id')) {
            $query->with('accountingAccount:id,code,name');
        }
        if ($this->supportsExpenseItems()) {
            $query->with(['items.accountingAccount:id,code,name']);
        }

        $expenses = $query->orderBy('date', 'desc')->orderBy('id', 'desc')->get();

        $invoiceQuery = Invoice::where('atelier_id', $atelierId);
        $this->applyExpenseDateFilter($invoiceQuery, $request);
        $invoices = $invoiceQuery->orderBy('date', 'desc')->orderBy('id', 'desc')->get();

        $accounts = AccountingAccount::query()
            ->forAtelier($atelierId)
            ->active()
            ->orderBy('code')
            ->get();
        $byId = $accounts->keyBy(fn (AccountingAccount $row) => (int) $row->id);
        $byCode = $accounts->keyBy('code');
        $allowedIds = ChartOfAccountsSeeder::expenseLinkableAccounts($atelierId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowedLookup = array_fill_keys($allowedIds, true);

        $payrollExpenseIds = [];
        if (Schema::hasTable('employee_payroll_payments') && $expenses->isNotEmpty()) {
            $payrollExpenseIds = DB::table('employee_payroll_payments')
                ->whereIn('expense_id', $expenses->pluck('id')->all())
                ->whereIn('payment_type', ['salary', 'advance'])
                ->pluck('expense_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();
        }

        $directAmount = [];
        $directCount = [];
        $resolvedByExpenseId = [];

        foreach ($expenses as $expense) {
            if ($this->supportsExpenseItems() && $expense->items->isNotEmpty()) {
                foreach ($expense->items as $item) {
                    $accountId = (int) ($item->accounting_account_id ?? 0);
                    if ($accountId <= 0 || ! isset($allowedLookup[$accountId])) {
                        $accountId = $this->resolveExpenseCategoryAccountId(
                            $expense,
                            $allowedLookup,
                            $byCode,
                            $payrollExpenseIds
                        );
                    }
                    if ($accountId <= 0) {
                        continue;
                    }
                    $directAmount[$accountId] = ($directAmount[$accountId] ?? 0) + (float) $item->total;
                    $directCount[$accountId] = ($directCount[$accountId] ?? 0) + 1;
                }
                continue;
            }
            $accountId = $this->resolveExpenseCategoryAccountId(
                $expense,
                $allowedLookup,
                $byCode,
                $payrollExpenseIds
            );
            if ($accountId <= 0) {
                continue;
            }
            $resolvedByExpenseId[(int) $expense->id] = $accountId;
            $directAmount[$accountId] = ($directAmount[$accountId] ?? 0) + (float) $expense->amount;
            $directCount[$accountId] = ($directCount[$accountId] ?? 0) + 1;
        }

        $purchaseAccount = $byCode->get(ChartOfAccountsSeeder::CODE_INV_CATALOG);
        $purchaseAccountId = $purchaseAccount ? (int) $purchaseAccount->id : 0;
        $resolvedByInvoiceId = [];
        foreach ($invoices as $invoice) {
            if ($purchaseAccountId <= 0) {
                break;
            }
            $resolvedByInvoiceId[(int) $invoice->id] = $purchaseAccountId;
            $directAmount[$purchaseAccountId] = ($directAmount[$purchaseAccountId] ?? 0) + (float) $invoice->amount;
            $directCount[$purchaseAccountId] = ($directCount[$purchaseAccountId] ?? 0) + 1;
        }

        // مصرف اعتبار وفاداری فقط روی ۶۱۳ دیده می‌شود و وارد جمع هزینه‌ها و والدها نمی‌شود.
        $loyaltyAccount = $byCode->get(ChartOfAccountsSeeder::CODE_LOYALTY);
        $loyaltyAccountId = $loyaltyAccount ? (int) $loyaltyAccount->id : 0;
        $loyaltyExpenses = collect();
        $loyaltyAmount = 0.0;
        $loyaltyCount = 0;
        if ($loyaltyAccountId > 0 && CustomerCreditExpenseService::supports()) {
            $loyaltyQuery = Expense::where('atelier_id', $atelierId)
                ->where('credit_source', CustomerCreditExpenseService::SOURCE_LOYALTY)
                ->where('amount', '>=', 0.01);
            $this->applyExpenseDateFilter($loyaltyQuery, $request);
            $loyaltyExpenses = $loyaltyQuery->orderBy('date', 'desc')->orderBy('id', 'desc')->get();
            foreach ($loyaltyExpenses as $loyaltyExpense) {
                $loyaltyAmount += (float) $loyaltyExpense->amount;
                $loyaltyCount++;
            }
            $loyaltyAmount = round($loyaltyAmount, 2);
        }

        $childrenMap = [];
        foreach ($accounts as $account) {
            $parentId = $account->parent_id ? (int) $account->parent_id : 0;
            $childrenMap[$parentId][] = (int) $account->id;
        }

        $selectedAccountId = $request->filled('account_id') ? (int) $request->input('account_id') : 0;
        $selectedDescendantIds = [];
        if ($selectedAccountId > 0 && isset($byId[$selectedAccountId])) {
            $selectedDescendantIds = $this->collectAccountDescendantIds($selectedAccountId, $childrenMap);
            $selectedDescendantIds[$selectedAccountId] = true;
        }

        $items = [];
        foreach ($expenses as $expense) {
            if ($this->supportsExpenseItems() && $expense->relationLoaded('items') && $expense->items->isNotEmpty()) {
                foreach ($expense->items as $item) {
                    $resolvedId = (int) ($item->accounting_account_id ?? 0);
                    if ($resolvedId <= 0 || ! isset($allowedLookup[$resolvedId])) {
                        $resolvedId = $this->resolveExpenseCategoryAccountId(
                            $expense,
                            $allowedLookup,
                            $byCode,
                            $payrollExpenseIds
                        );
                    }
                    if ($resolvedId <= 0) {
                        continue;
                    }
                    if ($selectedAccountId > 0 && ! isset($selectedDescendantIds[$resolvedId])) {
                        continue;
                    }
                    $account = $byId[$resolvedId] ?? null;
                    $items[] = [
                        'id' => (int) $expense->id,
                        'source' => 'expense',
                        'title' => ($expense->title ? $expense->title.' / ' : '').($item->title ?: 'ردیف'),
                        'amount' => (float) $item->total,
                        'type' => $expense->type,
                        'date' => $expense->date,
                        'user_name' => $expense->user_name,
                        'accounting_account_id' => $resolvedId,
                        'accounting_account' => $account ? [
                            'id' => (int) $account->id,
                            'code' => $account->code,
                            'name' => $account->name,
                        ] : null,
                    ];
                }
                continue;
            }
            $resolvedId = $resolvedByExpenseId[(int) $expense->id] ?? 0;
            if ($resolvedId <= 0) {
                continue;
            }
            if ($selectedAccountId > 0 && ! isset($selectedDescendantIds[$resolvedId])) {
                continue;
            }
            $account = $byId[$resolvedId] ?? null;
            $items[] = [
                'id' => (int) $expense->id,
                'source' => 'expense',
                'title' => $expense->title,
                'amount' => (float) $expense->amount,
                'type' => $expense->type,
                'date' => $expense->date,
                'user_name' => $expense->user_name,
                'accounting_account_id' => $resolvedId,
                'accounting_account' => $account ? [
                    'id' => (int) $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                ] : null,
            ];
        }
        foreach ($invoices as $invoice) {
            $resolvedId = $resolvedByInvoiceId[(int) $invoice->id] ?? 0;
            if ($resolvedId <= 0) {
                continue;
            }
            if ($selectedAccountId > 0 && ! isset($selectedDescendantIds[$resolvedId])) {
                continue;
            }
            $account = $byId[$resolvedId] ?? null;
            $items[] = [
                'id' => (int) $invoice->id,
                'source' => 'invoice',
                'title' => $invoice->title ?: ('فاکتور #'.$invoice->id),
                'amount' => (float) $invoice->amount,
                'type' => 'فاکتور',
                'date' => $invoice->date,
                'user_name' => $invoice->user_name,
                'accounting_account_id' => $resolvedId,
                'accounting_account' => $account ? [
                    'id' => (int) $account->id,
                    'code' => $account->code,
                    'name' => 'فاکتور خرید',
                ] : [
                    'id' => 0,
                    'code' => ChartOfAccountsSeeder::CODE_INV_CATALOG,
                    'name' => 'فاکتور خرید',
                ],
            ];
        }
        if ($loyaltyAccountId > 0 && $selectedAccountId === $loyaltyAccountId) {
            $loyaltyAccountRow = $byId[$loyaltyAccountId] ?? $loyaltyAccount;
            foreach ($loyaltyExpenses as $loyaltyExpense) {
                $items[] = [
                    'id' => (int) $loyaltyExpense->id,
                    'source' => 'expense',
                    'title' => $loyaltyExpense->title,
                    'amount' => (float) $loyaltyExpense->amount,
                    'type' => $loyaltyExpense->type,
                    'date' => $loyaltyExpense->date,
                    'user_name' => $loyaltyExpense->user_name,
                    'accounting_account_id' => $loyaltyAccountId,
                    'accounting_account' => $loyaltyAccountRow ? [
                        'id' => (int) $loyaltyAccountRow->id,
                        'code' => $loyaltyAccountRow->code,
                        'name' => $loyaltyAccountRow->name,
                    ] : null,
                ];
            }
        }

        usort($items, function (array $a, array $b) {
            $dateCmp = strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''));
            if ($dateCmp !== 0) {
                return $dateCmp;
            }

            return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
        });

        $itemsTotal = count($items);
        $itemsLimit = $request->has('items_limit') ? (int) $request->input('items_limit') : 20;
        $itemsOffset = max(0, (int) $request->input('items_offset', 0));
        if ($itemsLimit > 0) {
            $itemsLimit = min($itemsLimit, 100);
            $items = array_slice($items, $itemsOffset, $itemsLimit);
        }

        $tree = [];
        foreach ($accounts->filter(fn (AccountingAccount $row) => $row->parent_id === null) as $root) {
            if (! $this->isExpenseCategoryRoot($root)) {
                continue;
            }
            $node = $this->buildExpenseCategoryTreeNode(
                $root,
                $childrenMap,
                $byId,
                $directAmount,
                $directCount
            );
            if ($node !== null) {
                $tree[] = $node;
            }
        }
        if ($loyaltyAccountId > 0) {
            $tree = $this->applyInformationalLoyaltyToTree(
                $tree,
                $loyaltyAccountId,
                $loyaltyAmount,
                $loyaltyCount
            );
        }

        $totalAmount = array_sum($directAmount);
        $totalCount = array_sum($directCount);
        $selectedAccount = null;
        if ($selectedAccountId > 0 && isset($byId[$selectedAccountId])) {
            $acc = $byId[$selectedAccountId];
            $selectedAccount = [
                'id' => (int) $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'amount' => array_sum(array_map(
                    fn ($id) => $directAmount[$id] ?? 0,
                    array_keys($selectedDescendantIds)
                )),
                'count' => array_sum(array_map(
                    fn ($id) => $directCount[$id] ?? 0,
                    array_keys($selectedDescendantIds)
                )),
            ];
            if ($selectedAccountId === $loyaltyAccountId) {
                $selectedAccount['amount'] = $loyaltyAmount;
                $selectedAccount['count'] = $loyaltyCount;
            }
        }

        return response([
            'tree' => $tree,
            'total_amount' => (float) $totalAmount,
            'total_count' => (int) $totalCount,
            'items' => $items,
            'items_total' => $itemsTotal,
            'selected_account' => $selectedAccount,
            'meta' => [
                'atelier_id' => $atelierId,
                'filter' => $request->input('filter', 'month'),
                'type' => 'all',
                'accounting_ready' => true,
            ],
        ], 200);
    }

    /**
     * آمار کلی هزینه‌ها
     */
    public function statistics(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        $allQuery = Expense::where('atelier_id', $atelierId);
        $expenseQuery = CustomerCreditExpenseService::excludeFromTotals(clone $allQuery);

        $totalExpenses = (clone $expenseQuery)->sum('amount');

        $totalCurrentExpenses = (clone $expenseQuery)->where('type', 'جاری')->sum('amount');

        $totalCapitalExpenses = (clone $expenseQuery)->where('type', 'سرمایه')->sum('amount');

        $expensesByUser = (clone $expenseQuery)->select(
            'user_name',
            DB::raw('SUM(CASE WHEN type = "جاری" THEN amount ELSE 0 END) as total_current'),
            DB::raw('SUM(CASE WHEN type = "سرمایه" THEN amount ELSE 0 END) as total_capital'),
            DB::raw('SUM(amount) as total')
        )
        ->groupBy('user_name')
        ->orderBy('user_name')
        ->get();

        $totalManualPurchases = ManualTrade::sumAmount($atelierId, ManualTrade::TYPE_PURCHASE);
        $totalManualSales = ManualTrade::sumAmount($atelierId, ManualTrade::TYPE_SALE);

        return response([
            'total_expenses' => (float) $totalExpenses + $totalManualPurchases,
            'total_current_expenses' => (float) $totalCurrentExpenses + $totalManualPurchases,
            'total_capital_expenses' => (float) $totalCapitalExpenses,
            'total_manual_purchases' => $totalManualPurchases,
            'total_manual_sales' => $totalManualSales,
            'customer_credit_expenses' => CustomerCreditExpenseService::sumForAtelier($atelierId),
            'customer_credit_loyalty' => CustomerCreditExpenseService::sumForAtelier(
                $atelierId,
                CustomerCreditExpenseService::SOURCE_LOYALTY
            ),
            'customer_credit_returns' => CustomerCreditExpenseService::sumForAtelier(
                $atelierId,
                CustomerCreditExpenseService::SOURCE_RETURN
            ),
            'customer_credit_manual' => CustomerCreditExpenseService::sumForAtelier(
                $atelierId,
                CustomerCreditExpenseService::SOURCE_MANUAL
            ),
            'expenses_by_user' => $expensesByUser,
            'meta' => ['atelier_id' => $atelierId],
        ], 200);
    }

    /**
     * فیلتر تاریخ هزینه‌ها (شمسی). پیش‌فرض در byCategory ماه جاری است.
     */
    protected function applyExpenseDateFilter($query, Request $request): void
    {
        if (! $request->has('filter')) {
            return;
        }

        if ($request->filter === 'today') {
            $query->whereDate('date', Carbon::today());
        } elseif ($request->filter === 'week') {
            $now = Jalalian::now();
            $dayOfWeek = $now->getDayOfWeek();
            $startOfWeek = Jalalian::now()->subDays($dayOfWeek)->toCarbon()->startOfDay();
            $endOfWeek = Jalalian::now()->addDays(6 - $dayOfWeek)->toCarbon()->endOfDay();
            $query->whereBetween('date', [$startOfWeek, $endOfWeek]);
        } elseif ($request->filter === 'month') {
            $now = Jalalian::now();
            $startOfMonth = (new Jalalian($now->getYear(), $now->getMonth(), 1))->toCarbon()->startOfDay();
            $endOfMonth = (new Jalalian($now->getYear(), $now->getMonth(), 1))->addMonths(1)->subDays(1)->toCarbon()->endOfDay();
            $query->whereBetween('date', [$startOfMonth, $endOfMonth]);
        } elseif ($request->filter === 'year') {
            $year = Jalalian::now()->getYear();
            $startOfYear = (new Jalalian($year, 1, 1))->toCarbon()->startOfDay();
            $endOfYear = (new Jalalian($year, 12, 29))->toCarbon()->endOfDay();
            $query->whereBetween('date', [$startOfYear, $endOfYear]);
        } elseif ($request->filter === 'range') {
            if ($request->has('from_date')) {
                $fromDate = json_decode($request->input('from_date'));
                if (is_object($fromDate) && isset($fromDate->year, $fromDate->month, $fromDate->day)) {
                    $fromCarbon = (new Jalalian($fromDate->year, $fromDate->month, $fromDate->day))->toCarbon()->startOfDay();
                    $query->where('date', '>=', $fromCarbon);
                }
            }
            if ($request->has('to_date')) {
                $toDate = json_decode($request->input('to_date'));
                if (is_object($toDate) && isset($toDate->year, $toDate->month, $toDate->day)) {
                    $toCarbon = (new Jalalian($toDate->year, $toDate->month, $toDate->day))->toCarbon()->endOfDay();
                    $query->where('date', '<=', $toCarbon);
                }
            }
        }
    }

    /**
     * حساب مؤثر دسته برای گزارش (لینک مستقیم یا fallback نوع/عنوان).
     *
     * @param  array<int, true>  $allowedLookup
     * @param  \Illuminate\Support\Collection<string, AccountingAccount>  $byCode
     * @param  array<int, mixed>  $payrollExpenseIds
     */
    protected function resolveExpenseCategoryAccountId(
        Expense $expense,
        array $allowedLookup,
        $byCode,
        array $payrollExpenseIds
    ): int {
        if (Schema::hasColumn('expenses', 'accounting_account_id')) {
            $linkedId = (int) ($expense->accounting_account_id ?? 0);
            if ($linkedId > 0 && isset($allowedLookup[$linkedId])) {
                return $linkedId;
            }
        }

        $code = ChartOfAccountsSeeder::CODE_EXPENSE;
        if (($expense->type ?? '') === 'سرمایه') {
            $code = ChartOfAccountsSeeder::CODE_CAPEX;
        } elseif (isset($payrollExpenseIds[(int) $expense->id])) {
            $code = ChartOfAccountsSeeder::CODE_PAYROLL;
        } else {
            $title = (string) ($expense->title ?? '');
            if ($title !== '' && preg_match('/پرداخت حقوق|مساعده/u', $title)) {
                $code = ChartOfAccountsSeeder::CODE_PAYROLL;
            }
        }

        $account = $byCode->get($code);

        return $account ? (int) $account->id : 0;
    }

    protected function isExpenseCategoryRoot(AccountingAccount $root): bool
    {
        if ($root->kind === AccountingAccount::KIND_EXPENSE) {
            return true;
        }

        return strpos((string) $root->code, '1') === 0;
    }

    /**
     * @param  array<int, array<int, int>>  $childrenMap
     * @return array<int, true>
     */
    protected function collectAccountDescendantIds(int $accountId, array $childrenMap): array
    {
        $ids = [];
        $stack = $childrenMap[$accountId] ?? [];
        while (! empty($stack)) {
            $childId = (int) array_pop($stack);
            if (isset($ids[$childId])) {
                continue;
            }
            $ids[$childId] = true;
            foreach ($childrenMap[$childId] ?? [] as $grandChildId) {
                $stack[] = (int) $grandChildId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, array<int, int>>  $childrenMap
     * @param  \Illuminate\Support\Collection<int, AccountingAccount>  $byId
     * @param  array<int, float>  $directAmount
     * @param  array<int, int>  $directCount
     * @return array<string, mixed>|null
     */
    protected function buildExpenseCategoryTreeNode(
        AccountingAccount $account,
        array $childrenMap,
        $byId,
        array $directAmount,
        array $directCount
    ): ?array {
        $id = (int) $account->id;
        $code = (string) $account->code;
        $isPurchasePath = $code === '11' || $code === '113' || strpos($code, '113') === 0;
        $isExpenseBranch = $account->kind === AccountingAccount::KIND_EXPENSE
            || $account->isCapex($byId)
            || $code === AccountingAccount::CODE_NONCURRENT_ASSETS
            || $code === '1'
            || $isPurchasePath;

        if (! $isExpenseBranch) {
            return null;
        }

        $children = [];
        $rolledAmount = (float) ($directAmount[$id] ?? 0);
        $rolledCount = (int) ($directCount[$id] ?? 0);

        foreach ($childrenMap[$id] ?? [] as $childId) {
            $child = $byId->get((int) $childId);
            if (! $child) {
                continue;
            }
            $childNode = $this->buildExpenseCategoryTreeNode(
                $child,
                $childrenMap,
                $byId,
                $directAmount,
                $directCount
            );
            if ($childNode === null) {
                continue;
            }
            $rolledAmount += (float) $childNode['amount'];
            $rolledCount += (int) $childNode['count'];
            $children[] = $childNode;
        }

        $isAssetCapexPath = $code === '1'
            || $code === AccountingAccount::CODE_NONCURRENT_ASSETS
            || $account->isCapex($byId);
        // شاخهٔ دارایی / خرید کالا فقط وقتی مبلغ دارد؛ درخت هزینه‌ها همیشه کامل است
        if (($isAssetCapexPath || $isPurchasePath) && $account->kind !== AccountingAccount::KIND_EXPENSE) {
            if ($rolledAmount <= 0 && empty($children)) {
                return null;
            }
        }

        $displayName = $account->name;
        if ($code === ChartOfAccountsSeeder::CODE_INV_CATALOG) {
            $displayName = 'فاکتور خرید';
        }

        return [
            'id' => $id,
            'parent_id' => $account->parent_id ? (int) $account->parent_id : null,
            'code' => $account->code,
            'name' => $displayName,
            'level' => $account->level,
            'kind' => $account->kind,
            'amount' => $rolledAmount,
            'count' => $rolledCount,
            'direct_amount' => (float) ($directAmount[$id] ?? 0),
            'direct_count' => (int) ($directCount[$id] ?? 0),
            'children' => $children,
        ];
    }

    /**
     * مبلغ ۶۱۳ را فقط روی همان گره می‌گذارد تا جمع والد و جمع کل عوض نشود.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    protected function applyInformationalLoyaltyToTree(array $nodes, int $accountId, float $amount, int $count): array
    {
        foreach ($nodes as $index => $node) {
            if ((int) ($node['id'] ?? 0) === $accountId) {
                $nodes[$index]['amount'] = $amount;
                $nodes[$index]['count'] = $count;
                $nodes[$index]['direct_amount'] = $amount;
                $nodes[$index]['direct_count'] = $count;
                $nodes[$index]['outside_total'] = true;
                $nodes[$index]['note'] = 'مصرف اعتبار وفاداری؛ جدا از جمع هزینه‌ها و قبلاً از سود فروش کم شده. تخفیف فاکتور در گزارش فروش است. برای دیدن خریدها روی همین ردیف بزنید.';
            }
            if (! empty($node['children']) && is_array($node['children'])) {
                $nodes[$index]['children'] = $this->applyInformationalLoyaltyToTree(
                    $node['children'],
                    $accountId,
                    $amount,
                    $count
                );
            }
        }

        return $nodes;
    }

    protected function supportsExpenseItems(): bool
    {
        return Schema::hasTable('expense_items');
    }

    protected function decodeItemsPayload(Request $request): void
    {
        $items = $request->input('items');
        if (is_string($items) && $items !== '') {
            $decoded = json_decode($items, true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }
    }

    protected function itemsWereSent(Request $request): bool
    {
        return $request->exists('items');
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    protected function normalizedItemsFromRequest(Request $request): ?array
    {
        if (! $request->exists('items') && ! $request->has('items')) {
            return [];
        }

        $raw = $request->input('items');
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_array($raw)) {
            return null;
        }

        $rows = [];
        foreach (array_values($raw) as $index => $item) {
            if (! is_array($item)) {
                return null;
            }
            $title = trim((string) ($item['title'] ?? $item['name'] ?? ''));
            if ($title === '') {
                return null;
            }
            $unitPrice = $item['unit_price'] ?? $item['price'] ?? null;
            $quantity = $item['quantity'] ?? $item['qty'] ?? null;
            if ($unitPrice === null || $quantity === null) {
                return null;
            }
            $unitPrice = (float) $unitPrice;
            $quantity = (float) $quantity;
            if ($unitPrice < 0 || $quantity <= 0) {
                return null;
            }
            $base = round($unitPrice * $quantity, 2);
            $vat = $this->normalizeItemVat($item, $base);
            if ($vat === null) {
                return null;
            }
            $discount = round(max(0, (float) ($item['discount_amount'] ?? $item['discount'] ?? 0)), 2);
            if ($discount > round($base + $vat['vat_amount'], 2) + 0.001) {
                return null;
            }
            $unit = strtolower(trim((string) ($item['unit_type'] ?? '')));
            if (! in_array($unit, ['piece', 'kg', 'liter'], true)) {
                $unit = 'piece';
            }
            $rows[] = [
                'title' => mb_substr($title, 0, 255),
                'unit_price' => round($unitPrice, 2),
                'quantity' => round($quantity, 3),
                'unit_type' => $unit,
                'total' => $base,
                'vat_mode' => $vat['vat_mode'],
                'vat_percent' => $vat['vat_percent'],
                'vat_amount' => $vat['vat_amount'],
                'discount_amount' => $discount,
                'accounting_account_id' => isset($item['accounting_account_id']) ? (int) $item['accounting_account_id'] : 0,
                'sort_order' => $index,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{vat_mode: string, vat_percent: float|null, vat_amount: float}|null
     */
    protected function normalizeItemVat(array $item, float $base): ?array
    {
        $mode = strtolower(trim((string) ($item['vat_mode'] ?? 'none')));
        if (! in_array($mode, ['none', 'percent', 'amount'], true)) {
            return null;
        }
        if ($mode === 'percent') {
            $percent = round((float) ($item['vat_percent'] ?? 0), 2);
            if ($percent < 0 || $percent > 100) {
                return null;
            }

            return [
                'vat_mode' => 'percent',
                'vat_percent' => $percent,
                'vat_amount' => round($base * $percent / 100, 2),
            ];
        }
        if ($mode === 'amount') {
            $amount = round((float) ($item['vat_amount'] ?? 0), 2);
            if ($amount < 0) {
                return null;
            }

            return [
                'vat_mode' => 'amount',
                'vat_percent' => null,
                'vat_amount' => $amount,
            ];
        }

        return [
            'vat_mode' => 'none',
            'vat_percent' => null,
            'vat_amount' => 0.0,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function sumItemTotals(array $rows): float
    {
        $sum = 0.0;
        foreach ($rows as $row) {
            $sum += (float) $row['total'];
        }

        return round($sum, 2);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<int, array<string, mixed>>  $itemRows
     * @return array<string, mixed>
     */
    protected function applyItemHeaderTotals(array $fields, array $itemRows): array
    {
        $lineVat = round(array_sum(array_map(static function (array $row) {
            return (float) ($row['vat_amount'] ?? 0);
        }, $itemRows)), 2);
        $fields['vat_mode'] = $lineVat > 0.009 ? PurchaseVatService::MODE_AMOUNT : PurchaseVatService::MODE_NONE;
        $fields['vat_percent'] = null;
        $fields['vat_amount'] = $lineVat;
        if (Schema::hasColumn('expenses', 'discount_amount')) {
            $fields['discount_amount'] = round(array_sum(array_map(static function (array $row) {
                return (float) ($row['discount_amount'] ?? 0);
            }, $itemRows)), 2);
        }
        $firstAccount = 0;
        $hasCapital = false;
        $hasOpex = false;
        foreach ($itemRows as $row) {
            $accountId = (int) ($row['accounting_account_id'] ?? 0);
            if ($firstAccount <= 0 && $accountId > 0) {
                $firstAccount = $accountId;
            }
            $account = $accountId > 0 ? AccountingAccount::query()->find($accountId) : null;
            $capital = $account && $account->isCapex();
            $hasCapital = $hasCapital || $capital;
            $hasOpex = $hasOpex || ! $capital;
        }
        if ($firstAccount > 0) {
            $fields['accounting_account_id'] = $firstAccount;
        }
        $fields['type'] = $hasCapital && ! $hasOpex ? 'سرمایه' : 'جاری';

        return $fields;
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemRows
     */
    protected function applyItemAccounts(int $atelierId, array &$itemRows): ?string
    {
        if ($itemRows === []) {
            return null;
        }
        if (! $this->supportsExpenseItems()) {
            return 'جدول جزئیات هزینه آماده نیست. فایل docs/add-expense-items-and-number.sql را اجرا کنید.';
        }
        $allowed = ChartOfAccountsSeeder::expenseLinkableAccounts($atelierId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $accountingOn = $allowed !== [];
        foreach ($itemRows as $index => $row) {
            $id = (int) ($row['accounting_account_id'] ?? 0);
            if ($id <= 0) {
                if ($accountingOn) {
                    return 'برای هر ردیف هزینه یک حساب تفصیلی انتخاب کنید.';
                }
                $itemRows[$index]['accounting_account_id'] = null;
                continue;
            }
            if ($accountingOn && ! in_array($id, $allowed, true)) {
                return 'حساب تفصیلی ردیف «'.$row['title'].'» برای هزینه قابل استفاده نیست.';
            }
            $itemRows[$index]['accounting_account_id'] = $id;
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function syncExpenseItems(Expense $expense, array $rows): void
    {
        if (! $this->supportsExpenseItems()) {
            if ($rows !== []) {
                throw new RuntimeException('جدول جزئیات هزینه آماده نیست. فایل docs/add-expense-items-and-number.sql را اجرا کنید.');
            }

            return;
        }

        $expense->items()->delete();
        foreach ($rows as $row) {
            ExpenseItem::create([
                'expense_id' => $expense->id,
                'title' => $row['title'],
                'unit_price' => $row['unit_price'],
                'quantity' => $row['quantity'],
                'unit_type' => $row['unit_type'] ?? 'piece',
                'total' => $row['total'],
                'vat_mode' => $row['vat_mode'] ?? 'none',
                'vat_percent' => $row['vat_percent'] ?? null,
                'vat_amount' => $row['vat_amount'] ?? 0,
                'discount_amount' => $row['discount_amount'] ?? 0,
                'accounting_account_id' => $row['accounting_account_id'] ?: null,
                'sort_order' => $row['sort_order'] ?? 0,
            ]);
        }
    }
}

