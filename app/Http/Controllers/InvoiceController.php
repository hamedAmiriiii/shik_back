<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\AccountingDocumentPoster;
use App\Services\ConsumableInvoiceSyncService;
use App\Services\DocumentKindTransferService;
use App\Services\DocumentPaymentService;
use App\Services\ProductInvoiceSyncService;
use App\Services\PurchaseVatService;
use App\Services\RawMaterialInvoiceService;
use App\Services\ShopBeneficiaryService;
use App\Tools\ImageTools;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Morilog\Jalali\Jalalian;
use RuntimeException;

class InvoiceController extends Controller
{
    /**
     * نمایش لیست فاکتورها (همان فروشگاه)
     * GET /api/invoices?per_page=20&page=1
     */
    public function index(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        DocumentPaymentService::repairUncoveredInvoiceSplits((int) $atelierId);

        $query = Invoice::query()
            ->where(function ($q) use ($atelierId) {
                $q->where('atelier_id', $atelierId)
                    ->orWhereNull('atelier_id');
            })
            ->orderBy('id', 'desc');

        if ($this->supportsInvoiceItems()) {
            $query->with('items');
        }
        if (DocumentPaymentService::supportsSplits()) {
            $query->with('payments.cheque');
        }

        if (ShopBeneficiaryService::supports('invoices')) {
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

        if ($this->supportsPaymentAccount('invoices')) {
            $query->with(['shopAccount', 'cheque']);

            if ($request->filled('shop_account_id')) {
                $query->where('shop_account_id', (int) $request->input('shop_account_id'));
            }
        }

        if (DocumentPaymentService::supports(new Invoice()) && $request->filled('payment_method')) {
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
        if (DocumentPaymentService::supports(new Invoice()) && $request->filled('payment_status') && in_array($request->input('payment_status'), ['paid', 'unpaid', 'partial'], true)) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        $searchDataModel = json_decode($request->input('searchFilterModel'));
        if ($searchDataModel) {
            $query->where(function ($q) use ($searchDataModel) {
                $applyInvoiceNumber = function ($builder, string $raw): void {
                    if (! Schema::hasColumn('invoices', 'number')) {
                        return;
                    }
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
                    $builder->orWhere('number', $num);
                };

                $applyItemTitle = function ($builder, string $raw): void {
                    $term = trim($raw);
                    if ($term === '' || ! $this->supportsInvoiceItems()) {
                        return;
                    }
                    $builder->orWhereHas('items', function ($iq) use ($term) {
                        $iq->where('title', 'like', '%'.$term.'%');
                    });
                };

                if (is_object($searchDataModel)) {
                    if (isset($searchDataModel->title)) {
                        $q->where('title', 'like', '%'.$searchDataModel->title.'%');
                    }
                    if (isset($searchDataModel->description)) {
                        $q->orWhere('description', 'like', '%'.$searchDataModel->description.'%');
                    }
                    if (isset($searchDataModel->user_name)) {
                        $q->orWhere('user_name', 'like', '%'.$searchDataModel->user_name.'%');
                    }
                    if (isset($searchDataModel->number)) {
                        $applyInvoiceNumber($q, (string) $searchDataModel->number);
                    }
                    if (isset($searchDataModel->item_title)) {
                        $applyItemTitle($q, (string) $searchDataModel->item_title);
                    }
                } elseif (is_string($searchDataModel)) {
                    $term = trim($searchDataModel);
                    $q->where('title', 'like', '%'.$term.'%')
                        ->orWhere('description', 'like', '%'.$term.'%')
                        ->orWhere('user_name', 'like', '%'.$term.'%');
                    $applyInvoiceNumber($q, $term);
                    $applyItemTitle($q, $term);
                }
            });
        }

        if ($request->has('filter')) {
            if ($request->filter === 'today') {
                $query->whereDate('date', Carbon::today());
            } elseif ($request->filter === 'week') {
                $now = Jalalian::now();
                $dayOfWeek = $now->getDayOfWeek();
                $startOfWeekJalali = Jalalian::now()->subDays($dayOfWeek);
                $endOfWeekJalali = Jalalian::now()->addDays(6 - $dayOfWeek);
                $startOfWeek = $startOfWeekJalali->toCarbon()->startOfDay();
                $endOfWeek = $endOfWeekJalali->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfWeek, $endOfWeek]);
            } elseif ($request->filter === 'month') {
                $now = Jalalian::now();
                $year = $now->getYear();
                $month = $now->getMonth();
                $startOfMonthJalali = new Jalalian($year, $month, 1);
                $startOfMonth = $startOfMonthJalali->toCarbon()->startOfDay();
                $endOfMonthJalali = (new Jalalian($year, $month, 1))->addMonths(1)->subDays(1);
                $endOfMonth = $endOfMonthJalali->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfMonth, $endOfMonth]);
            } elseif ($request->filter === 'year') {
                $now = Jalalian::now();
                $year = $now->getYear();
                $startOfYear = (new Jalalian($year, 1, 1))->toCarbon()->startOfDay();
                $endOfYear = (new Jalalian($year, 12, 29))->toCarbon()->endOfDay();
                $query->whereBetween('date', [$startOfYear, $endOfYear]);
            } elseif ($request->filter === 'range') {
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

        $payableSql = 'amount';
        if (Schema::hasColumn('invoices', 'vat_amount')) {
            $payableSql .= ' + COALESCE(vat_amount, 0)';
        }
        if (Schema::hasColumn('invoices', 'discount_amount')) {
            $payableSql .= ' - COALESCE(discount_amount, 0)';
        }
        $totalAmount = (clone $query)->sum(DB::raw($payableSql));

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $invoices = $query->paginate($perPage, ['*'], 'page', $page);
        $invoices->appends($request->except('page'));

        $needBreakdown = $request->boolean('with_payment_breakdown')
            || in_array($request->input('payment_status'), ['unpaid', 'partial'], true);
        if ($needBreakdown && DocumentPaymentService::supportsSplits()) {
            $invoices->getCollection()->transform(function (Invoice $invoice) {
                return $this->withDetails($invoice);
            });
        }

        $invoicesArray = $invoices->toArray();
        $invoicesArray['total_amount'] = (float) $totalAmount;

        return response($invoicesArray, 200);
    }

    /**
     * افزودن فاکتور جدید
     */
    public function store(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'ثبت فاکتور فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        $this->prepareInvoiceRequest($request);

        $itemRows = $this->normalizedItemsFromRequest($request);
        if ($itemRows === null) {
            return response()->json(['message' => 'فرمت آیتم‌های فاکتور نامعتبر است.'], 422);
        }
        $itemsSent = $this->itemsWereSent($request);

        $fields = $request->validate(array_merge([
            'amount' => ($itemsSent && $itemRows !== [] ? 'nullable' : 'required').'|numeric|min:0',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'image' => 'nullable',
            'image_base64' => 'nullable|string',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
        ], PurchaseVatService::requestRules(), $this->paymentAccountRules('invoices'), DocumentPaymentService::requestRules(), ShopBeneficiaryService::requestRules('invoices')));

        $amountConflict = $this->amountConflictWithItems($request, $itemRows);
        if ($amountConflict !== null) {
            return response()->json(['message' => $amountConflict], 422);
        }

        if ($itemRows !== []) {
            $fields['amount'] = $this->sumItemTotals($itemRows);
        }

        $beneficiaryError = ShopBeneficiaryService::applyToFields($atelierId, $fields, false, 'invoices');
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

        $fields['user_name'] = trim($user->name.' '.$user->last_name);
        $fields['date'] = $this->resolveInvoiceDate($request) ?: Carbon::now()->format('Y-m-d');
        $fields['atelier_id'] = $atelierId;
        unset($fields['invoice_date']);

        try {
            PurchaseVatService::applyToCreateFields($atelierId, $fields, 'invoices');
            if ($itemsSent && $itemRows !== []) {
                $lineVat = round(array_sum(array_map(static function (array $row) {
                    return (float) ($row['vat_amount'] ?? 0);
                }, $itemRows)), 2);
                $fields['vat_mode'] = $lineVat > 0.009 ? PurchaseVatService::MODE_AMOUNT : PurchaseVatService::MODE_NONE;
                $fields['vat_percent'] = null;
                $fields['vat_amount'] = $lineVat;
                $fields['discount_amount'] = round(array_sum(array_map(static function (array $row) {
                    return (float) ($row['discount_amount'] ?? 0);
                }, $itemRows)), 2);
            }
            $discount = round(max(0, (float) ($fields['discount_amount'] ?? 0)), 2);
            $gross = round((float) $fields['amount'] + (float) ($fields['vat_amount'] ?? 0), 2);
            if ($discount > $gross + 0.001) {
                throw new RuntimeException('مبلغ تخفیف از جمع فاکتور و ارزش افزوده بیشتر است.');
            }
            if ($discount > 0.009 && ! Schema::hasColumn('invoices', 'discount_amount')) {
                throw new RuntimeException('ستون تخفیف فاکتور آماده نیست. SQL مواد مصرفی را اجرا کنید.');
            }
            if (Schema::hasColumn('invoices', 'discount_amount')) {
                $fields['discount_amount'] = $discount;
            } else {
                unset($fields['discount_amount']);
            }
            $payable = round(max(0, $gross - $discount), 2);
            $invoice = DB::transaction(function () use ($fields, $atelierId, $itemRows, $request, $payable) {
                $paymentSource = $fields;
                $payment = DocumentPaymentService::resolveOnCreate(
                    $atelierId,
                    $fields,
                    $payable,
                    'invoices'
                );
                DocumentPaymentService::unsetPaymentRequestFields($fields);
                unset($fields['image'], $fields['image_base64']);
                $fields = array_merge($fields, $payment);

                $invoice = Invoice::create($fields);
                $this->syncInvoiceItems($invoice, $itemRows);
                $this->syncStockTarget($invoice, $request, $itemRows, collect());
                DocumentPaymentService::attachChequeFromRequest($invoice, $paymentSource, $fields['user_name']);
                $this->saveInvoiceImageFromRequest($invoice, $request);
                AccountingDocumentPoster::syncInvoice($invoice->fresh(['payments', 'rawMaterialLots']));

                return $invoice;
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withDetails($invoice->fresh()), 201);
    }

    /**
     * نمایش جزئیات یک فاکتور
     */
    public function show(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        return response($this->withDetails($invoice), 200);
    }

    /**
     * ویرایش اطلاعات فاکتور
     */
    public function update(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        if ($this->supportsInvoiceItems()) {
            $invoice->loadMissing('items');
        }

        $this->prepareInvoiceRequest($request);

        $itemRows = $this->normalizedItemsFromRequest($request);
        if ($itemRows === null) {
            return response()->json(['message' => 'فرمت آیتم‌های فاکتور نامعتبر است.'], 422);
        }
        $itemsSent = $this->itemsWereSent($request);

        $fields = $request->validate(array_merge([
            'amount' => 'sometimes|nullable|numeric|min:0',
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'date' => 'nullable',
            'invoice_date' => 'nullable',
            'image' => 'nullable',
            'image_base64' => 'nullable|string',
            'remove_image' => 'nullable|boolean',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
        ], PurchaseVatService::requestRules(), $this->paymentAccountRules('invoices'), ShopBeneficiaryService::requestRules('invoices'), DocumentPaymentService::requestRules()));

        unset($fields['invoice_date']);
        if ($request->exists('date') || $request->exists('invoice_date')) {
            $resolvedDate = $this->resolveInvoiceDate($request);
            if (! $resolvedDate) {
                return response()->json(['message' => 'تاریخ فاکتور نامعتبر است.'], 422);
            }
            $fields['date'] = $resolvedDate;
        } else {
            unset($fields['date']);
        }

        $beneficiaryError = ShopBeneficiaryService::applyToFields((int) $invoice->atelier_id, $fields, true, 'invoices');
        if ($beneficiaryError) {
            return response()->json(['message' => $beneficiaryError], 422);
        }

        $existingItemRows = $invoice->hasLineItems()
            ? $invoice->items->map(function (InvoiceItem $item) {
                return ['total' => (float) $item->total];
            })->all()
            : [];

        if ($itemsSent) {
            if ($itemRows !== []) {
                $amountConflict = $this->amountConflictWithItems($request, $itemRows);
                if ($amountConflict !== null) {
                    return response()->json(['message' => $amountConflict], 422);
                }
                $fields['amount'] = $this->sumItemTotals($itemRows);
            } elseif (! $this->requestSentAmount($request)) {
                unset($fields['amount']);
            }
        } elseif ($invoice->hasLineItems()) {
            if ($this->requestSentAmount($request)) {
                $itemsSum = $this->sumItemTotals($existingItemRows);
                if (abs(round((float) $request->input('amount'), 2) - $itemsSum) > 0.001) {
                    return response()->json([
                        'message' => $this->amountWithItemsMessage($itemsSum, $request->input('amount')),
                    ], 422);
                }
            }
            unset($fields['amount']);
        }

        if (array_key_exists('shop_account_id', $fields)) {
            $accountError = $this->paymentAccountError((int) $invoice->atelier_id, $fields['shop_account_id']);
            if ($accountError) {
                return response()->json(['message' => $accountError], 422);
            }
        }

        try {
            $newAmount = (float) ($fields['amount'] ?? $invoice->amount);
            if ($itemsSent && $itemRows !== []) {
                $newAmount = $this->sumItemTotals($itemRows);
            } elseif (! $itemsSent && $invoice->hasLineItems()) {
                $newAmount = $invoice->itemsSum();
            }
            $vatFields = array_merge([
                'vat_mode' => $invoice->vat_mode ?? PurchaseVatService::MODE_NONE,
                'vat_percent' => $invoice->vat_percent,
                'vat_amount' => $invoice->vat_amount,
            ], array_intersect_key($fields, array_flip(['vat_mode', 'vat_percent', 'vat_amount'])));
            $vatNorm = PurchaseVatService::normalize((int) $invoice->atelier_id, $newAmount, $vatFields, 'invoices');
            $fields['vat_mode'] = $vatNorm['vat_mode'];
            $fields['vat_percent'] = $vatNorm['vat_percent'];
            $fields['vat_amount'] = $vatNorm['vat_amount'];
            if ($itemsSent && $itemRows !== []) {
                $lineVat = round(array_sum(array_map(static function (array $row) {
                    return (float) ($row['vat_amount'] ?? 0);
                }, $itemRows)), 2);
                $fields['vat_mode'] = $lineVat > 0.009 ? PurchaseVatService::MODE_AMOUNT : PurchaseVatService::MODE_NONE;
                $fields['vat_percent'] = null;
                $fields['vat_amount'] = $lineVat;
            }
            $newPayable = round($newAmount + (float) $fields['vat_amount'], 2);
            if ($itemsSent && $itemRows !== []) {
                $request->merge([
                    'discount_amount' => round(array_sum(array_map(static function (array $row) {
                        return (float) ($row['discount_amount'] ?? 0);
                    }, $itemRows)), 2),
                ]);
            }
            if ($request->exists('discount_amount')) {
                $discount = round(max(0, (float) $request->input('discount_amount')), 2);
                if ($discount > 0.009 && ! Schema::hasColumn('invoices', 'discount_amount')) {
                    throw new RuntimeException('ستون تخفیف فاکتور آماده نیست. SQL مواد مصرفی را اجرا کنید.');
                }
                if ($discount > $newPayable + 0.001) {
                    throw new RuntimeException('مبلغ تخفیف از جمع فاکتور و ارزش افزوده بیشتر است.');
                }
                if (Schema::hasColumn('invoices', 'discount_amount')) {
                    $fields['discount_amount'] = $discount;
                    $newPayable = round($newPayable - $discount, 2);
                }
            } elseif (Schema::hasColumn('invoices', 'discount_amount')) {
                $newPayable = round($newPayable - (float) ($invoice->discount_amount ?? 0), 2);
            }
            $oldPayable = PurchaseVatService::payableAmount($invoice);
            $payableDelta = round($newPayable - $oldPayable, 2);
            $paymentsReplaced = DocumentPaymentService::requestReplacesSplits($request, $invoice);
            if ($payableDelta > 0.01) {
                if (! DocumentPaymentService::requestSettlesPayableDelta($request)) {
                    throw new RuntimeException('مبلغ فاکتور زیاد شد؛ مانده را مشخص کنید که نقد، چک یا نسیه است.');
                }
                $splits = DocumentPaymentService::splitsFromFields($fields, $payableDelta, $invoice);
                DocumentPaymentService::assertAccountSplits((int) $invoice->atelier_id, $splits, $invoice);
            } elseif ($payableDelta < -0.01) {
                // کاهش مبلغ بعد از ذخیره، اول از نسیه و بعد از حساب پرداخت‌شده اصلاح می‌شود.
            } elseif ($paymentsReplaced) {
                $splits = DocumentPaymentService::splitsFromFields($fields, $newPayable, $invoice);
                DocumentPaymentService::assertAccountSplits((int) $invoice->atelier_id, $splits, $invoice);
            } else {
                $accountId = $fields['shop_account_id'] ?? $invoice->shop_account_id;
                $settled = $accountId
                    ? DocumentPaymentService::settledAmountOnAccount($invoice, (int) $invoice->shop_account_id)
                    : 0.0;
                if ($accountId && $settled > 0) {
                    DocumentPaymentService::assertCanDebit(
                        (int) $invoice->atelier_id,
                        (int) $accountId,
                        $settled,
                        $invoice
                    );
                }
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            DB::transaction(function () use ($invoice, $fields, $itemRows, $itemsSent, $request) {
                $oldPayable = PurchaseVatService::payableAmount($invoice);
                $settleDelta = DocumentPaymentService::requestSettlesPayableDelta($request);
                $paymentsReplaced = ! $settleDelta && DocumentPaymentService::requestReplacesSplits($request, $invoice);
                $paymentSource = ($paymentsReplaced || $settleDelta) ? $fields : null;
                $nextAccountId = $fields['shop_account_id'] ?? null;
                $previousAccountId = $invoice->shop_account_id;
                DocumentPaymentService::ensureLegacySplit($invoice);
                DocumentPaymentService::unsetPaymentRequestFields($fields);
                unset($fields['image'], $fields['image_base64'], $fields['remove_image'], $fields['settle_delta']);
                if ($paymentsReplaced) {
                    AccountingDocumentPoster::reverseInvoice($invoice);
                }
                $invoice->update($fields);
                if ($itemsSent) {
                    $previousItems = $invoice->items()->get();
                    $this->syncInvoiceItems($invoice, $itemRows);
                    $this->syncStockTarget($invoice, $request, $itemRows, $previousItems);
                    if (! array_key_exists('amount', $fields) && $invoice->hasLineItems()) {
                        $invoice->update(['amount' => $invoice->itemsSum()]);
                    }
                } elseif ($request->boolean('sync_consumables') || $request->boolean('sync_raw_materials') || $request->boolean('sync_products')) {
                    throw new RuntimeException('برای ثبت موجودی باید اقلام فاکتور ارسال شود.');
                }
                $freshInvoice = $invoice->fresh(['payments']);
                $newPayable = PurchaseVatService::payableAmount($freshInvoice);
                $payableDelta = round($newPayable - $oldPayable, 2);
                if ($payableDelta > 0.01) {
                    if (! $paymentSource) {
                        throw new RuntimeException('مبلغ فاکتور زیاد شد؛ مانده را مشخص کنید که نقد، چک یا نسیه است.');
                    }
                    DocumentPaymentService::appendPayableIncrease(
                        $freshInvoice,
                        $paymentSource,
                        $payableDelta,
                        (string) $invoice->user_name
                    );
                } elseif ($payableDelta < -0.01) {
                    DocumentPaymentService::reducePayableToDocumentAmount($freshInvoice);
                } elseif ($paymentSource) {
                    DocumentPaymentService::replaceSplits($freshInvoice, $paymentSource, (string) $invoice->user_name);
                } else {
                    if ($nextAccountId && (int) $nextAccountId !== (int) $previousAccountId) {
                        DocumentPaymentService::syncSettledAccount($freshInvoice, $nextAccountId);
                    }
                    DocumentPaymentService::alignSplitsToDocumentAmount($invoice->fresh(['payments']), true);
                }
                DocumentPaymentService::assertSplitsMatchDocument($invoice->fresh(['payments']));
                if ($request->boolean('remove_image') && ! $this->requestHasImage($request)) {
                    $this->deleteInvoiceImage($invoice);
                    $invoice->update(['image_path' => null]);
                } else {
                    $this->saveInvoiceImageFromRequest($invoice, $request);
                }
                AccountingDocumentPoster::syncInvoice($invoice->fresh(['payments', 'rawMaterialLots']));
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withDetails($invoice->fresh()), 200);
    }

    /**
     * حذف فاکتور
     */
    public function destroy(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        $clearedCheque = \App\Models\Cheque::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', \App\Models\Cheque::STATUS_CLEARED)
            ->exists();
        if ($clearedCheque || ($invoice->cheque && $invoice->cheque->status === \App\Models\Cheque::STATUS_CLEARED)) {
            return response()->json([
                'message' => 'این فاکتور با چک وصول‌شده ثبت شده و قابل حذف نیست.',
            ], 422);
        }

        $pendingCheques = \App\Models\Cheque::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', \App\Models\Cheque::STATUS_PENDING)
            ->get();
        $this->deleteInvoiceImage($invoice);

        try {
            DB::transaction(function () use ($invoice, $pendingCheques) {
                foreach ($pendingCheques as $cheque) {
                    $cheque->update(['status' => \App\Models\Cheque::STATUS_CANCELLED, 'invoice_id' => null]);
                }

                if (Schema::hasTable('raw_material_lots')) {
                    $invoice->load('rawMaterialLots');
                    foreach ($invoice->rawMaterialLots as $lot) {
                        if (! $lot->isUntouched()) {
                            throw new RuntimeException(
                                'بخشی از مواد این فاکتور مصرف شده و قابل حذف نیست. ابتدا تولید/فروش را برگردانید.'
                            );
                        }
                    }
                    foreach ($invoice->rawMaterialLots as $lot) {
                        $lot->delete();
                    }
                }

                AccountingDocumentPoster::reverseInvoice($invoice);
                $invoice->delete();
            });
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response(['message' => 'فاکتور با موفقیت حذف شد'], 200);
    }

    /**
     * انتقال فاکتور خرید به هزینه
     * POST /api/invoices/{invoice}/convert-to-expense
     */
    public function convertToExpense(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        try {
            $expense = (new DocumentKindTransferService())->invoiceToExpense($invoice);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'فاکتور به هزینه منتقل شد. ردیف‌ها را از جزئیات هزینه به تفصیل درست وصل کنید.',
            'expense' => $expense,
        ], 200);
    }

    /**
     * تسویه نسیه/چک از حساب — فقط اگر موجودی کافی باشد.
     * POST /api/invoices/{invoice}/settle  { "shop_account_id": 1 }
     */
    public function settle(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        $fields = $request->validate([
            'shop_account_id' => 'required|integer|exists:shop_accounts,id',
            'amount' => 'nullable|numeric|min:0.01',
            'settlement_batch_id' => 'nullable|string|max:36',
        ]);

        $accountError = $this->paymentAccountError((int) $invoice->atelier_id, $fields['shop_account_id']);
        if ($accountError) {
            return response()->json(['message' => $accountError], 422);
        }

        try {
            $invoice = DocumentPaymentService::settle(
                $invoice,
                (int) $fields['shop_account_id'],
                isset($fields['amount']) ? (float) $fields['amount'] : null,
                true,
                $fields['settlement_batch_id'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withDetails($invoice), 200);
    }

    /**
     * مصرف اعتبار ظهرنویسی / پیش‌پرداخت ذینفع روی نسیهٔ فاکتور.
     * POST /api/invoices/{invoice}/apply-advance  { "amount": optional }
     */
    public function applyAdvance(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        $fields = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        try {
            $result = \App\Services\BeneficiaryAdvanceService::applyToDocument(
                $invoice,
                isset($fields['amount']) ? (float) $fields['amount'] : null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'اعتبار ظهرنویسی به مبلغ '.number_format($result['applied']).' تومان روی فاکتور مصرف شد.',
            'applied' => $result['applied'],
            'invoice' => $this->withDetails($invoice->fresh()),
        ], 200);
    }

    /**
     * آپلود یا جایگزینی عکس فاکتور
     * POST /api/invoices/{invoice}/image
     */
    public function uploadImage(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        $request->validate([
            'image' => 'nullable',
            'image_base64' => 'nullable|string',
        ]);

        if (! $this->requestHasImage($request)) {
            return response()->json(['message' => 'فایل عکس را ارسال کنید.'], 422);
        }

        try {
            $this->saveInvoiceImageFromRequest($invoice, $request);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response($this->withDetails($invoice->fresh()), 200);
    }

    /**
     * حذف عکس فاکتور
     * DELETE /api/invoices/{invoice}/image
     */
    public function deleteImage(Request $request, Invoice $invoice)
    {
        $this->assertModelBelongsToStaffAtelier($request, $invoice);

        $this->deleteInvoiceImage($invoice);
        if (Schema::hasColumn('invoices', 'image_path')) {
            $invoice->update(['image_path' => null]);
        }

        return response($this->withDetails($invoice->fresh()), 200);
    }

    protected function withDetails(Invoice $invoice): Invoice
    {
        $relations = [];
        if ($this->supportsInvoiceItems()) {
            $relations[] = 'items';
        }
        if ($this->supportsPaymentAccount('invoices')) {
            $relations[] = 'shopAccount';
            $relations[] = 'cheque';
        }
        if (DocumentPaymentService::supportsSplits()) {
            $relations[] = 'payments.cheque';
            $relations[] = 'payments.shopAccount';
        }
        if (ShopBeneficiaryService::supports('invoices')) {
            $relations[] = 'beneficiary';
        }
        if ($relations !== []) {
            $invoice->loadMissing($relations);
        }

        DocumentPaymentService::alignSplitsToDocumentAmount($invoice);
        $invoice->loadMissing(['payments.cheque', 'payments.shopAccount']);

        $invoice = ShopBeneficiaryService::attachTo($this->attachPaymentAccount($invoice));
        $invoice->setAttribute('payment_breakdown', DocumentPaymentService::breakdown($invoice));
        if ($invoice->beneficiary_id) {
            $invoice->setAttribute(
                'beneficiary_advance_available',
                \App\Services\BeneficiaryAdvanceService::availableBalance(
                    (int) $invoice->atelier_id,
                    (int) $invoice->beneficiary_id
                )
            );
        }
        if (Schema::hasTable('consumable_material_lots')) {
            $invoice->setAttribute(
                'has_consumable_lots',
                $invoice->consumableMaterialLots()->exists()
            );
        } else {
            $invoice->setAttribute('has_consumable_lots', false);
        }
        if (Schema::hasTable('raw_material_lots') && Schema::hasColumn('raw_material_lots', 'invoice_id')) {
            $invoice->setAttribute(
                'has_raw_material_lots',
                $invoice->rawMaterialLots()->exists()
            );
        } else {
            $invoice->setAttribute('has_raw_material_lots', false);
        }

        // فاکتورهای قدیمی: نوع انبار روی خود فاکتور بود — برای نمایش روی هر قلم هم برگردان
        if ($invoice->relationLoaded('items')) {
            $invoiceTarget = Schema::hasColumn('invoices', 'stock_target')
                ? (string) ($invoice->stock_target ?? '')
                : '';
            if (! in_array($invoiceTarget, InvoiceItem::stockTargets(), true)) {
                if ($invoice->getAttribute('has_consumable_lots')) {
                    $invoiceTarget = InvoiceItem::STOCK_CONSUMABLE;
                } elseif ($invoice->getAttribute('has_raw_material_lots')) {
                    $invoiceTarget = InvoiceItem::STOCK_RAW;
                } else {
                    $invoiceTarget = '';
                }
            }
            foreach ($invoice->items as $item) {
                // برای UI نوع حسابداری (شامل سرمایه/هزینه) را برگردان؛ نه فقط نوع انبار
                $item->setAttribute(
                    'stock_target',
                    $item->postingKind($invoiceTarget !== '' ? $invoiceTarget : null)
                );
            }
        }

        return $invoice;
    }

    protected function withAccount(Invoice $invoice): Invoice
    {
        return $this->withDetails($invoice);
    }

    protected function supportsInvoiceItems(): bool
    {
        return Schema::hasTable('invoice_items');
    }

    protected function resolveInvoiceDate(Request $request): ?string
    {
        $fromParts = DocumentPaymentService::parseJalaliDate($request->input('invoice_date', $request->input('date')));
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

    protected function prepareInvoiceRequest(Request $request): void
    {
        $this->mergeRequestPayload($request, [
            'amount',
            'title',
            'description',
            'date',
            'invoice_date',
            'items',
            'discount_amount',
            'image',
            'image_base64',
            'remove_image',
            'shop_account_id',
            'payment_method',
            'cheque',
            'cheque_id',
            'payments',
            'cash_amount',
            'cheque_amount',
            'credit_amount',
            'beneficiary_id',
            'user_shiksho_id',
            'settle_delta',
        ]);

        $items = $request->input('items');
        if (is_string($items) && $items !== '') {
            $decoded = json_decode($items, true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }

        $payments = $request->input('payments');
        if (is_string($payments) && $payments !== '') {
            $decoded = json_decode($payments, true);
            if (is_array($decoded)) {
                $request->merge(['payments' => $decoded]);
            }
        }
    }

    protected function itemsWereSent(Request $request): bool
    {
        return $request->exists('items');
    }

    /**
     * @return array<int, array{title: string, unit_price: float, quantity: float, total: float, sort_order: int}>|null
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

            $title = trim((string) ($item['title'] ?? $item['name'] ?? $item['عنوان'] ?? ''));
            if ($title === '') {
                return null;
            }

            $unitPrice = $item['unit_price'] ?? $item['price'] ?? $item['unitPrice'] ?? $item['فی'] ?? null;
            $quantity = $item['quantity'] ?? $item['qty'] ?? $item['count'] ?? $item['تعداد'] ?? null;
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
                $unit = '';
            }
            $salePrice = $item['sale_price'] ?? null;
            $salePrice = $salePrice === null || $salePrice === '' ? null : round((float) $salePrice, 2);

            $stockTargetSet = array_key_exists('stock_target', $item) || array_key_exists('stock_kind', $item);
            $stockTarget = strtolower(trim((string) ($item['stock_target'] ?? $item['stock_kind'] ?? '')));
            if (! in_array($stockTarget, InvoiceItem::postingTargets(), true)) {
                $stockTarget = '';
            }

            $rows[] = [
                'title' => mb_substr($title, 0, 255),
                'unit_price' => round($unitPrice, 2),
                'quantity' => round($quantity, 3),
                'unit_type' => $unit,
                'stock_target' => $stockTarget,
                'stock_target_set' => $stockTargetSet,
                'total' => $base,
                'vat_mode' => $vat['vat_mode'],
                'vat_percent' => $vat['vat_percent'],
                'vat_amount' => $vat['vat_amount'],
                'discount_amount' => $discount,
                'sale_price' => $salePrice,
                'barcode' => trim((string) ($item['barcode'] ?? '')),
                'sort_order' => $index,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array{total: float}>  $rows
     */
    protected function sumItemTotals(array $rows): float
    {
        $sum = 0.0;
        foreach ($rows as $row) {
            $sum += (float) $row['total'];
        }

        return round($sum, 2);
    }

    protected function requestSentAmount(Request $request): bool
    {
        if (! $request->exists('amount')) {
            return false;
        }

        $value = $request->input('amount');

        return $value !== null && $value !== '';
    }

    /**
     * فاکتور دارای آیتم نباید مبلغ کلی جدا از مجموع آیتم‌ها داشته باشد.
     *
     * @param  array<int, array{total: float}>  $itemRows
     */
    protected function amountConflictWithItems(Request $request, array $itemRows): ?string
    {
        if ($itemRows === [] || ! $this->requestSentAmount($request)) {
            return null;
        }

        $itemsSum = $this->sumItemTotals($itemRows);
        if (abs(round((float) $request->input('amount'), 2) - $itemsSum) <= 0.001) {
            return null;
        }

        return $this->amountWithItemsMessage($itemsSum, $request->input('amount'));
    }

    protected function amountWithItemsMessage($itemsSum, $sentAmount): string
    {
        return 'این فاکتور آیتم دارد و مبلغ کلی جداگانه قبول نیست. مبلغ فاکتور برابر مجموع آیتم‌هاست ('
            .number_format((float) $itemsSum)
            .'). مبلغ ارسال‌شده ('
            .number_format((float) $sentAmount)
            .') را حذف کنید یا آیتم‌ها را اصلاح کنید.';
    }

    /**
     * @param  array<int, array{title: string, unit_price: float, quantity: float, total: float, sort_order: int}>  $rows
     */
    protected function syncInvoiceItems(Invoice $invoice, array $rows): void
    {
        if (! $this->supportsInvoiceItems()) {
            return;
        }

        $invoice->items()->delete();
        $withVat = Schema::hasColumn('invoice_items', 'vat_mode');
        if (! $withVat) {
            foreach ($rows as $row) {
                if ((float) ($row['vat_amount'] ?? 0) > 0.009) {
                    throw new RuntimeException('ستون ارزش افزوده اقلام آماده نیست. SQL مواد مصرفی را اجرا کنید.');
                }
            }
        }
        foreach ($rows as $row) {
            $payload = [
                'invoice_id' => $invoice->id,
                'title' => $row['title'],
                'unit_price' => $row['unit_price'],
                'quantity' => $row['quantity'],
                'total' => $row['total'],
                'sort_order' => $row['sort_order'],
            ];
            if ($withVat) {
                $payload['vat_mode'] = $row['vat_mode'] ?? 'none';
                $payload['vat_percent'] = $row['vat_percent'] ?? null;
                $payload['vat_amount'] = $row['vat_amount'] ?? 0;
            }
            if (Schema::hasColumn('invoice_items', 'discount_amount')) {
                $payload['discount_amount'] = $row['discount_amount'] ?? 0;
            } elseif ((float) ($row['discount_amount'] ?? 0) > 0.009) {
                throw new RuntimeException('ستون تخفیف اقلام آماده نیست. SQL تخفیف ردیف فاکتور را اجرا کنید.');
            }
            $unit = (string) ($row['unit_type'] ?? '');
            if ($unit !== '' && Schema::hasColumn('invoice_items', 'unit_type')) {
                $payload['unit_type'] = $unit;
            } elseif (in_array($unit, ['kg', 'liter'], true)) {
                throw new RuntimeException('ستون واحد اقلام آماده نیست. database/sql/add_invoice_stock_target_and_units_manual.sql را اجرا کنید.');
            }
            $stockTarget = (string) ($row['stock_target'] ?? '');
            if ($stockTarget !== '' && Schema::hasColumn('invoice_items', 'stock_target')) {
                $payload['stock_target'] = $stockTarget;
            } elseif ($stockTarget !== '' && ! Schema::hasColumn('invoice_items', 'stock_target')) {
                throw new RuntimeException('ستون نوع قلم فاکتور آماده نیست. database/sql/add_invoice_item_stock_target_manual.sql را اجرا کنید.');
            }
            InvoiceItem::create($payload);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemRows
     * @param  \Illuminate\Support\Collection<int, InvoiceItem>  $previousItems
     */
    protected function syncStockTarget(Invoice $invoice, Request $request, array $itemRows, $previousItems): void
    {
        $invoiceTarget = Schema::hasColumn('invoices', 'stock_target')
            ? (string) ($invoice->stock_target ?? '')
            : '';
        if (! in_array($invoiceTarget, InvoiceItem::stockTargets(), true)) {
            $invoiceTarget = '';
        }

        $requestTarget = (string) $request->input('stock_target', '');
        if (! in_array($requestTarget, InvoiceItem::stockTargets(), true)) {
            if ($request->boolean('sync_consumables')) {
                $requestTarget = InvoiceItem::STOCK_CONSUMABLE;
            } elseif ($request->boolean('sync_raw_materials')) {
                $requestTarget = InvoiceItem::STOCK_RAW;
            } elseif ($request->boolean('sync_products')) {
                $requestTarget = InvoiceItem::STOCK_PRODUCT;
            } else {
                $requestTarget = '';
            }
        }

        $fallbackTarget = $requestTarget !== '' ? $requestTarget : $invoiceTarget;
        $anyExplicit = $this->itemRowsHaveExplicitStockTarget($itemRows)
            || $this->invoiceItemsHaveExplicitStockTarget($previousItems);

        // اگر هنوز نوع روی قلم‌ها نیست و درخواست نوع واحد دارد، همه را همان نوع بگیر
        if (! $anyExplicit && $fallbackTarget !== '') {
            foreach ($itemRows as $index => $row) {
                if (($row['stock_target'] ?? '') === '') {
                    $itemRows[$index]['stock_target'] = $fallbackTarget;
                }
            }
            if (Schema::hasColumn('invoice_items', 'stock_target')) {
                InvoiceItem::query()
                    ->where('invoice_id', $invoice->id)
                    ->where(function ($q) {
                        $q->whereNull('stock_target')->orWhere('stock_target', '');
                    })
                    ->update(['stock_target' => $fallbackTarget]);
            }
            $anyExplicit = true;
        }

        $kinds = $this->collectStockKindsFromRows($itemRows, $fallbackTarget, $anyExplicit);
        $previousKinds = [];
        foreach ($previousItems as $prev) {
            /** @var InvoiceItem $prev */
            $resolved = $prev->resolvedStockTarget($fallbackTarget !== '' ? $fallbackTarget : null);
            if ($resolved !== null) {
                $kinds[$resolved] = true;
                $previousKinds[$resolved] = true;
            }
        }

        // اگر قلم‌ها نوع دارند یا درخواست همگام‌سازی انبار آمده، هر نوع را جدا همگام کن
        $shouldSync = $kinds !== []
            || $request->boolean('sync_consumables')
            || $request->boolean('sync_raw_materials')
            || $request->boolean('sync_products')
            || $requestTarget !== '';

        if (! $shouldSync) {
            if (Schema::hasColumn('invoices', 'stock_target')) {
                $invoice->update(['stock_target' => null]);
            }

            return;
        }

        $fresh = $invoice->fresh(['items']);
        if (isset($kinds[InvoiceItem::STOCK_CONSUMABLE])
            || isset($previousKinds[InvoiceItem::STOCK_CONSUMABLE])
            || $request->boolean('sync_consumables')
            || $requestTarget === InvoiceItem::STOCK_CONSUMABLE
            || $fresh->consumableMaterialLots()->exists()
        ) {
            app(ConsumableInvoiceSyncService::class)->syncFromInvoice($fresh);
            $fresh = $invoice->fresh(['items']);
        }
        if (isset($kinds[InvoiceItem::STOCK_RAW])
            || isset($previousKinds[InvoiceItem::STOCK_RAW])
            || $request->boolean('sync_raw_materials')
            || $requestTarget === InvoiceItem::STOCK_RAW
            || $fresh->rawMaterialLots()->exists()
        ) {
            app(RawMaterialInvoiceService::class)->syncFromInvoice($fresh);
            $fresh = $invoice->fresh(['items']);
        }
        if (isset($kinds[InvoiceItem::STOCK_PRODUCT])
            || isset($previousKinds[InvoiceItem::STOCK_PRODUCT])
            || $request->boolean('sync_products')
            || $requestTarget === InvoiceItem::STOCK_PRODUCT
        ) {
            app(ProductInvoiceSyncService::class)->syncFromInvoice($fresh, $itemRows, $previousItems);
        }

        if (Schema::hasColumn('invoices', 'stock_target')) {
            $currentKinds = $this->collectStockKindsFromRows($itemRows, $fallbackTarget, $anyExplicit);
            $unique = array_values(array_filter(
                array_keys($currentKinds),
                static fn (string $kind) => in_array($kind, InvoiceItem::stockTargets(), true)
            ));
            $invoice->update([
                'stock_target' => count($unique) === 1 ? $unique[0] : null,
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemRows
     */
    protected function itemRowsHaveExplicitStockTarget(array $itemRows): bool
    {
        foreach ($itemRows as $row) {
            if (! empty($row['stock_target_set'])) {
                return true;
            }
            if (in_array((string) ($row['stock_target'] ?? ''), InvoiceItem::postingTargets(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, InvoiceItem>  $items
     */
    protected function invoiceItemsHaveExplicitStockTarget($items): bool
    {
        if (! Schema::hasColumn('invoice_items', 'stock_target')) {
            return false;
        }
        foreach ($items as $item) {
            if (in_array((string) ($item->stock_target ?? ''), InvoiceItem::postingTargets(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemRows
     * @return array<string, true>
     */
    protected function collectStockKindsFromRows(array $itemRows, string $fallbackTarget, bool $anyExplicit): array
    {
        $kinds = [];
        foreach ($itemRows as $row) {
            $own = (string) ($row['stock_target'] ?? '');
            if (in_array($own, InvoiceItem::stockTargets(), true)) {
                $kinds[$own] = true;
                continue;
            }
            if (! $anyExplicit && in_array($fallbackTarget, InvoiceItem::stockTargets(), true)) {
                $kinds[$fallbackTarget] = true;
            }
        }

        return $kinds;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{vat_mode: string, vat_percent: ?float, vat_amount: float}|null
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

    protected function requestHasImage(Request $request): bool
    {
        if ($request->hasFile('image')) {
            return true;
        }

        $value = $request->input('image_base64', $request->input('image'));

        return is_string($value) && $value !== '' && ! $request->hasFile('image');
    }

    protected function saveInvoiceImageFromRequest(Invoice $invoice, Request $request): void
    {
        if (! Schema::hasColumn('invoices', 'image_path') || ! $this->requestHasImage($request)) {
            return;
        }

        $ext = 'jpeg';
        $content = null;

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $origExt = strtolower((string) $file->getClientOriginalExtension());
            $ext = in_array($origExt, ['jpg', 'jpeg', 'png', 'webp'], true) ? $origExt : 'jpeg';
            if (! in_array(strtolower((string) $file->getClientOriginalExtension()), ['jpg', 'jpeg', 'png', 'webp'], true)
                && ! in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new RuntimeException('فرمت عکس باید jpg، png یا webp باشد.');
            }
            $content = file_get_contents($file->getRealPath());
        } else {
            $raw = (string) $request->input('image_base64', $request->input('image'));
            if (strpos($raw, ',') !== false) {
                $header = strtolower(strstr($raw, ',', true) ?: '');
                $raw = substr($raw, strpos($raw, ',') + 1);
                if (strpos($header, 'png') !== false) {
                    $ext = 'png';
                } elseif (strpos($header, 'webp') !== false) {
                    $ext = 'webp';
                }
            }
            $content = base64_decode($raw);
        }

        if ($content === false || $content === null || $content === '') {
            throw new RuntimeException('عکس فاکتور نامعتبر است.');
        }
        if (strlen($content) > 5 * 1024 * 1024) {
            throw new RuntimeException('حجم عکس نباید بیشتر از ۵ مگابایت باشد.');
        }

        $this->deleteInvoiceImage($invoice);

        $path = ImageTools::saveFile(
            "/invoices/{$invoice->id}/image_".time().".{$ext}",
            $content
        );
        $invoice->update(['image_path' => $path]);
    }

    protected function deleteInvoiceImage(Invoice $invoice): void
    {
        $path = $invoice->getOriginal('image_path') ?: ($invoice->attributes['image_path'] ?? $invoice->image_path ?? null);
        if ($path && Storage::exists('public/'.$path)) {
            Storage::delete('public/'.$path);
        }
    }
}
