<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\UserShiksho;
use App\Services\DocumentPaymentService;
use App\Services\ShopBeneficiaryService;
use App\Services\ShopStaffAccess;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BeneficiaryController extends Controller
{
    /**
     * لیست کاربران فروشگاه با جمع خرید از آن‌ها و بدهی به آن‌ها.
     * GET /api/beneficiaries?q=&per_page=20&only_with_docs=1
     */
    public function index(Request $request)
    {
        $this->assertCanViewBeneficiaries($request);
        $atelierId = $this->shopAtelierIdOrAbort($request);

        // ذینفع سیستمی + وصل کردن فاکتور/هزینه‌های بدون ذینفع به «بستانکار نامشخص»
        ShopBeneficiaryService::backfillNullBeneficiaries($atelierId);

        $query = UserShiksho::query()->where('atelier_id', $atelierId);

        $q = trim((string) $request->input('q', $request->input('search', '')));
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('phone', 'like', '%'.$q.'%');
                if (Schema::hasColumn('user_shiksho', 'name')) {
                    $inner->orWhere('name', 'like', '%'.$q.'%');
                }
            });
        }

        $searchDataModel = json_decode($request->input('searchFilterModel'));
        if (is_object($searchDataModel)) {
            if (! empty($searchDataModel->phone)) {
                $query->where('phone', 'like', '%'.$searchDataModel->phone.'%');
            }
            if (! empty($searchDataModel->name) && Schema::hasColumn('user_shiksho', 'name')) {
                $query->where('name', 'like', '%'.$searchDataModel->name.'%');
            }
        }

        $invoiceAgg = $this->documentAggregateSubquery('invoices', $atelierId);
        $expenseAgg = $this->documentAggregateSubquery('expenses', $atelierId);
        if ($invoiceAgg) {
            $query->leftJoinSub($invoiceAgg, 'inv_agg', 'inv_agg.beneficiary_id', '=', 'user_shiksho.id');
        }
        if ($expenseAgg) {
            $query->leftJoinSub($expenseAgg, 'exp_agg', 'exp_agg.beneficiary_id', '=', 'user_shiksho.id');
        }

        $purchasedSql = $this->sumCoalesceSql($invoiceAgg, $expenseAgg, 'total');
        $unpaidSql = $this->sumCoalesceSql($invoiceAgg, $expenseAgg, 'unpaid');

        $query->select('user_shiksho.*')
            ->selectRaw($purchasedSql.' as purchased_total')
            ->selectRaw($unpaidSql.' as unpaid_total')
            // paid = purchased − unpaid روی مبلغ قابل‌پرداخت؛ نه SUM جدا روی amount بدون VAT
            ->selectRaw('GREATEST(0, '.$purchasedSql.' - '.$unpaidSql.') as paid_total')
            ->selectRaw(($invoiceAgg ? 'COALESCE(inv_agg.total, 0)' : '0').' as invoice_total')
            ->selectRaw(($expenseAgg ? 'COALESCE(exp_agg.total, 0)' : '0').' as expense_total')
            ->selectRaw(($invoiceAgg ? 'COALESCE(inv_agg.doc_count, 0)' : '0').' as invoice_count')
            ->selectRaw(($expenseAgg ? 'COALESCE(exp_agg.doc_count, 0)' : '0').' as expense_count');

        if ($request->boolean('only_with_docs')) {
            $query->whereRaw('('.$purchasedSql.') > 0');
        }

        $query->orderByRaw($unpaidSql.' DESC')
            ->orderByRaw($purchasedSql.' DESC')
            ->orderBy('user_shiksho.id', 'desc');

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = $query->paginate($perPage);

        $page->getCollection()->transform(function (UserShiksho $user) use ($atelierId) {
            ShopBeneficiaryService::hideSensitive($user);
            $user->purchased_total = round((float) $user->purchased_total, 2);
            $user->unpaid_total = round((float) $user->unpaid_total, 2);
            $user->paid_total = round(max(0, (float) $user->paid_total), 2);
            $user->invoice_total = round((float) $user->invoice_total, 2);
            $user->expense_total = round((float) $user->expense_total, 2);
            $user->invoice_count = (int) $user->invoice_count;
            $user->expense_count = (int) $user->expense_count;
            $user->advance_available = \App\Services\BeneficiaryAdvanceService::availableBalance(
                $atelierId,
                (int) $user->id
            );

            return $user;
        });

        return response($page, 200);
    }

    /**
     * جزئیات یک ذینفع: جمع خرید، بدهی، فاکتورها و هزینه‌ها.
     * GET /api/beneficiaries/{id}
     */
    public function show(Request $request, $id)
    {
        $this->assertCanViewBeneficiaries($request);
        $atelierId = $this->shopAtelierIdOrAbort($request);

        $user = ShopBeneficiaryService::findForShop($atelierId, (int) $id);
        if (! $user) {
            return response()->json(['message' => 'ذینفع یافت نشد.'], 404);
        }

        ShopBeneficiaryService::hideSensitive($user);
        $totals = ShopBeneficiaryService::totalsFor($user);

        $invoices = collect();
        if (ShopBeneficiaryService::supports('invoices')) {
            $invoiceQuery = Invoice::query()
                ->where('atelier_id', $atelierId)
                ->where('beneficiary_id', $user->id);
            if (DocumentPaymentService::supportsSplits()) {
                $invoiceQuery->with('payments.cheque');
            }
            $invoices = $invoiceQuery
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();
            $invoices->each(function (Invoice $invoice) {
                $this->attachPaymentAccount($invoice);
                if (DocumentPaymentService::supports($invoice)) {
                    $invoice->setAttribute('payment_breakdown', DocumentPaymentService::breakdown($invoice));
                }
            });
        }

        $expenses = collect();
        if (ShopBeneficiaryService::supports('expenses')) {
            $expenseQuery = Expense::query()
                ->where('atelier_id', $atelierId)
                ->where('beneficiary_id', $user->id);
            if (DocumentPaymentService::supportsSplits()) {
                $expenseQuery->with('payments.cheque');
            }
            $expenses = $expenseQuery
                ->orderByDesc('id')
                ->get();
            $expenses->each(function (Expense $expense) {
                $this->attachPaymentAccount($expense);
                if (DocumentPaymentService::supports($expense)) {
                    $expense->setAttribute('payment_breakdown', DocumentPaymentService::breakdown($expense));
                }
            });
        }

        return response([
            'beneficiary' => $user,
            'totals' => $totals,
            'invoices' => $invoices,
            'expenses' => $expenses,
        ], 200);
    }

    protected function assertCanViewBeneficiaries(Request $request): void
    {
        $user = $request->user();
        if (ShopStaffAccess::isOwner($user) || ShopStaffAccess::isPlatformAdmin($user)) {
            return;
        }
        if (
            ShopStaffAccess::can($user, 'invoices')
            || ShopStaffAccess::can($user, 'expenses')
            || ShopStaffAccess::can($user, 'customers')
        ) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'شما اجازهٔ مشاهده ذینفعان را ندارید.',
            'error' => 'شما اجازهٔ مشاهده ذینفعان را ندارید.',
        ], 403));
    }

    /**
     * @return \Illuminate\Database\Query\Builder|null
     */
    protected function documentAggregateSubquery(string $table, int $atelierId)
    {
        if (! ShopBeneficiaryService::supports($table)) {
            return null;
        }

        $payable = ShopBeneficiaryService::documentPayableSql($table);
        $unpaid = Schema::hasColumn($table, 'payment_status')
            ? 'SUM(CASE WHEN payment_status IN (\'unpaid\', \'partial\') THEN '.$payable.' ELSE 0 END)'
            : '0';

        $excludeLoyalty = static function ($q, string $alias = '') use ($table) {
            if ($table !== 'expenses' || ! Schema::hasColumn('expenses', 'credit_source')) {
                return;
            }
            $col = $alias !== '' ? $alias.'.credit_source' : 'credit_source';
            $q->where(function ($inner) use ($col) {
                $inner->whereNull($col)
                    ->orWhereNotIn($col, [
                        \App\Services\CustomerCreditExpenseService::SOURCE_LOYALTY,
                        \App\Services\CustomerCreditExpenseService::SOURCE_RETURN,
                        \App\Services\CustomerCreditExpenseService::SOURCE_MANUAL,
                    ]);
            });
        };

        // اگر document_payments باشد، بدهی را از نسیهٔ settle‌نشده می‌گیریم (شامل VAT)
        // و برای اسناد unpaid بدون ردیف پرداخت، مبلغ قابل‌پرداخت را جمع می‌کنیم.
        if (Schema::hasColumn($table, 'payment_status') && Schema::hasTable('document_payments')) {
            $fk = $table === 'expenses' ? 'expense_id' : 'invoice_id';
            $creditUnpaid = DB::table('document_payments as dp')
                ->join($table.' as d', 'd.id', '=', 'dp.'.$fk)
                ->where('d.atelier_id', $atelierId)
                ->whereNotNull('d.beneficiary_id')
                ->where('dp.method', DocumentPaymentService::METHOD_CREDIT)
                ->where('dp.settled', false);
            $excludeLoyalty($creditUnpaid, 'd');
            $creditUnpaid = $creditUnpaid
                ->groupBy('d.beneficiary_id')
                ->select('d.beneficiary_id')
                ->selectRaw('SUM(dp.amount) as credit_unpaid');

            $legacyUnpaid = DB::table($table.' as d')
                ->where('d.atelier_id', $atelierId)
                ->whereNotNull('d.beneficiary_id')
                ->where('d.payment_status', DocumentPaymentService::STATUS_UNPAID)
                ->whereNotIn('d.id', function ($q) use ($fk) {
                    $q->select($fk)->from('document_payments')->whereNotNull($fk);
                });
            $excludeLoyalty($legacyUnpaid, 'd');
            $legacyUnpaid = $legacyUnpaid
                ->groupBy('d.beneficiary_id')
                ->select('d.beneficiary_id')
                ->selectRaw('SUM('.ShopBeneficiaryService::documentPayableSql($table, 'd').') as legacy_unpaid');

            $main = DB::table($table.' as d')
                ->leftJoinSub($creditUnpaid, 'cu', 'cu.beneficiary_id', '=', 'd.beneficiary_id')
                ->leftJoinSub($legacyUnpaid, 'lu', 'lu.beneficiary_id', '=', 'd.beneficiary_id')
                ->where('d.atelier_id', $atelierId)
                ->whereNotNull('d.beneficiary_id');
            $excludeLoyalty($main, 'd');

            return $main
                ->groupBy('d.beneficiary_id')
                ->select('d.beneficiary_id')
                ->selectRaw('SUM('.ShopBeneficiaryService::documentPayableSql($table, 'd').') as total')
                ->selectRaw('COALESCE(MAX(cu.credit_unpaid), 0) + COALESCE(MAX(lu.legacy_unpaid), 0) as unpaid')
                ->selectRaw('COUNT(*) as doc_count');
        }

        $plain = DB::table($table)
            ->select('beneficiary_id')
            ->selectRaw('SUM('.$payable.') as total')
            ->selectRaw($unpaid.' as unpaid')
            ->selectRaw('COUNT(*) as doc_count')
            ->where('atelier_id', $atelierId)
            ->whereNotNull('beneficiary_id');
        $excludeLoyalty($plain);

        return $plain->groupBy('beneficiary_id');
    }

    protected function sumCoalesceSql($invoiceAgg, $expenseAgg, string $column): string
    {
        $inv = $invoiceAgg ? 'COALESCE(inv_agg.'.$column.', 0)' : '0';
        $exp = $expenseAgg ? 'COALESCE(exp_agg.'.$column.', 0)' : '0';

        return '('.$inv.' + '.$exp.')';
    }
}
