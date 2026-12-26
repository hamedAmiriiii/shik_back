<?php

namespace App\Http\Controllers;

use App\Models\Atelier;
use App\Models\Expense;
use App\Models\ManualTrade;
use App\Models\Product;
use App\Services\CustomerCreditExpenseService;
use App\Services\ShopSalesReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        CustomerCreditExpenseService::alignLoyaltyExpenses($atelierId);
        $reports = [];

        $todayTehran = Carbon::now()->setTimezone('Asia/Tehran');
        $todayData = ShopSalesReportService::salesAndProfitForDate($atelierId, $todayTehran);
        $reports['today'] = $this->formatPeriodReport($todayData);

        $yesterdayTehran = Carbon::now()->setTimezone('Asia/Tehran')->subDay();
        $yesterdayData = ShopSalesReportService::salesAndProfitForDate($atelierId, $yesterdayTehran);
        $reports['yesterday'] = $this->formatPeriodReport($yesterdayData);

        $carbonNow = Carbon::now()->setTimezone('Asia/Tehran');
        $dayOfWeekCarbon = $carbonNow->dayOfWeek;
        $dayOfWeekJalali = $dayOfWeekCarbon == 6 ? 0 : $dayOfWeekCarbon + 1;

        $nowJalali = Jalalian::fromCarbon($carbonNow);
        $startOfWeekJalali = (clone $nowJalali)->subDays($dayOfWeekJalali);
        $endOfWeekJalali = (clone $startOfWeekJalali)->addDays(6);
        $startOfWeek = $startOfWeekJalali->toCarbon()->startOfDay();
        $endOfWeek = $endOfWeekJalali->toCarbon()->endOfDay();
        $weekData = ShopSalesReportService::salesAndProfitForRange($atelierId, $startOfWeek, $endOfWeek);
        $reports['week'] = $this->formatPeriodReport($weekData);

        $now = Jalalian::now();
        $year = $now->getYear();
        $month = $now->getMonth();
        $startOfMonth = (new Jalalian($year, $month, 1))->toCarbon()->startOfDay();
        $endOfMonth = (new Jalalian($year, $month, 1))->addMonths(1)->subDays(1)->toCarbon()->endOfDay();
        $monthData = ShopSalesReportService::salesAndProfitForRange($atelierId, $startOfMonth, $endOfMonth);
        $reports['month'] = $this->formatPeriodReport($monthData);

        $lastMonthJalali = Jalalian::now()->subMonths(1);
        $lastYear = $lastMonthJalali->getYear();
        $lastMonth = $lastMonthJalali->getMonth();
        $startOfLastMonth = (new Jalalian($lastYear, $lastMonth, 1))->toCarbon()->startOfDay();
        $endOfLastMonth = (new Jalalian($lastYear, $lastMonth, 1))->addMonths(1)->subDays(1)->toCarbon()->endOfDay();
        $lastMonthData = ShopSalesReportService::salesAndProfitForRange($atelierId, $startOfLastMonth, $endOfLastMonth);
        $reports['last_month'] = $this->formatPeriodReport($lastMonthData);

        $yearNow = Jalalian::now()->getYear();
        $startOfYear = (new Jalalian($yearNow, 1, 1))->toCarbon()->startOfDay();
        $endOfYear = (new Jalalian($yearNow, 12, 29))->toCarbon()->endOfDay();
        $yearData = ShopSalesReportService::salesAndProfitForRange($atelierId, $startOfYear, $endOfYear);
        $reports['year'] = $this->formatPeriodReport($yearData);

        $warehouse = $this->getWarehouseInventory($atelierId);
        $reports['products_inventory'] = [
            'total_purchase_value' => $warehouse['goods']['total_purchase_value'],
            'total_sale_value' => $warehouse['goods']['total_sale_value'],
            'products' => $warehouse['products'],
            'produced_goods' => $warehouse['produced_goods'],
        ];
        $reports['raw_materials_inventory'] = $warehouse['raw_materials'];

        $reports['expenses'] = $this->getExpensesStatistics($atelierId);

        $reports['meta'] = [
            'atelier_id' => $atelierId,
            'atelier_code' => Atelier::where('id', $atelierId)->value('code'),
            'total_uncollected_installments' => ShopSalesReportService::totalUncollectedInstallments($atelierId),
        ];

        return response($reports, 200);
    }

    public function daily(Request $request)
    {
        $atelierId = $this->shopAtelierIdOrAbort($request);
        [$start, $end] = $this->dailyRange($request);

        if ($start->gt($end)) {
            abort(response()->json(['message' => 'تاریخ شروع باید قبل از تاریخ پایان یا همان روز باشد.'], 422));
        }

        $dayCount = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        if ($dayCount > 366) {
            abort(response()->json(['message' => 'بازه گزارش روزانه حداکثر ۳۶۶ روز است.'], 422));
        }

        return response(ShopSalesReportService::salesAndProfitByDay($atelierId, $start, $end), 200);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function dailyRange(Request $request): array
    {
        $now = Jalalian::now();
        $defaultStart = (new Jalalian($now->getYear(), $now->getMonth(), 1))->toCarbon()->timezone('Asia/Tehran')->startOfDay();
        $defaultEnd = Carbon::now('Asia/Tehran')->endOfDay();

        $start = $this->jalaliDay($request->input('start_date'), false) ?? $defaultStart;
        $end = $this->jalaliDay($request->input('end_date'), true) ?? $defaultEnd;

        return [$start, $end];
    }

    private function jalaliDay($value, bool $endOfDay): ?Carbon
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            $carbon = Jalalian::fromFormat('Y-m-d', str_replace('/', '-', $raw))
                ->toCarbon()
                ->timezone('Asia/Tehran');
        } catch (\Throwable $e) {
            abort(response()->json(['message' => 'تاریخ نامعتبر است.'], 422));
        }

        return $endOfDay ? $carbon->endOfDay() : $carbon->startOfDay();
    }

    /**
     * @param  array<string, float>  $data
     * @return array<string, float>
     */
    private function formatPeriodReport(array $data): array
    {
        return [
            'total_sales' => $data['sales'],
            'total_profit' => $data['profit'],
            'total_returns' => $data['returns'],
            'gross_sales' => $data['gross_sales'],
            'credit_earned_from_purchases' => $data['credit_earned_from_purchases'],
            'manual_credit_granted' => $data['manual_credit_granted'],
            'total_credit_granted' => $data['total_credit_granted'],
            'card_amount' => $data['card_amount'],
            'cash_amount' => $data['cash_amount'],
            'cash_and_card_total' => $data['cash_and_card_total'],
            'installments_collected' => $data['installments_collected'],
            'debts_collected' => $data['debts_collected'] ?? 0,
            'cheques_collected' => $data['cheques_collected'] ?? 0,
            'cheque_payments' => $data['cheque_payments'] ?? 0,
            'total_collected' => $data['total_collected'],
            'uncollected_installments' => $data['uncollected_installments'],
            'uncollected_debts' => $data['uncollected_debts'] ?? 0,
            'uncollected_cheques' => $data['uncollected_cheques'] ?? 0,
            'open_cheques' => $data['open_cheques'] ?? 0,
            'credit_used_total' => $data['credit_used_total'],
            'settlement_total' => $data['settlement_total'],
        ];
    }

    /**
     * موجودی انبار: فقط کالای باقی‌مانده + کالای تولیدی باقی‌مانده.
     * مواد اولیه جدا برمی‌گردد.
     *
     * @return array{
     *     products: array{total_purchase_value: float, total_sale_value: float},
     *     produced_goods: array{total_purchase_value: float, total_sale_value: float, stock_kg: float},
     *     goods: array{total_purchase_value: float, total_sale_value: float},
     *     raw_materials: array{total_purchase_value: float, total_sale_value: float, stock_kg: float}
     * }
     */
    private function getWarehouseInventory(int $atelierId): array
    {
        $products = $this->catalogProductsStockValue($atelierId);
        $produced = $this->producedGoodsStockValue($atelierId);
        $raw = $this->rawMaterialsStockValue($atelierId);

        return [
            'products' => $products,
            'produced_goods' => $produced,
            'goods' => [
                'total_purchase_value' => round($products['total_purchase_value'] + $produced['total_purchase_value'], 2),
                'total_sale_value' => round($products['total_sale_value'] + $produced['total_sale_value'], 2),
            ],
            'raw_materials' => $raw,
        ];
    }

    /**
     * @return array{total_purchase_value: float, total_sale_value: float}
     */
    private function catalogProductsStockValue(int $atelierId): array
    {
        $row = Product::query()
            ->where('atelier_id', $atelierId)
            ->where('quantity', '>', 0)
            ->selectRaw('SUM(purchase_price * quantity) as total_purchase_value')
            ->selectRaw('SUM(sale_price * quantity) as total_sale_value')
            ->first();

        return [
            'total_purchase_value' => round((float) ($row->total_purchase_value ?? 0), 2),
            'total_sale_value' => round((float) ($row->total_sale_value ?? 0), 2),
        ];
    }

    /**
     * @return array{total_purchase_value: float, total_sale_value: float, stock_kg: float}
     */
    private function producedGoodsStockValue(int $atelierId): array
    {
        $empty = [
            'total_purchase_value' => 0.0,
            'total_sale_value' => 0.0,
            'stock_kg' => 0.0,
        ];
        if (! Schema::hasTable('productions') || ! Schema::hasTable('produced_goods')) {
            return $empty;
        }

        $row = DB::table('productions')
            ->join('produced_goods', 'produced_goods.id', '=', 'productions.produced_good_id')
            ->where('productions.atelier_id', $atelierId)
            ->where('productions.remaining_kg', '>', 0)
            ->selectRaw('SUM(productions.remaining_kg * productions.cost_per_kg) as total_purchase_value')
            ->selectRaw('SUM(productions.remaining_kg * produced_goods.sale_price) as total_sale_value')
            ->selectRaw('SUM(productions.remaining_kg) as stock_kg')
            ->first();

        return [
            'total_purchase_value' => round((float) ($row->total_purchase_value ?? 0), 2),
            'total_sale_value' => round((float) ($row->total_sale_value ?? 0), 2),
            'stock_kg' => round((float) ($row->stock_kg ?? 0), 3),
        ];
    }

    /**
     * @return array{total_purchase_value: float, total_sale_value: float, stock_kg: float}
     */
    private function rawMaterialsStockValue(int $atelierId): array
    {
        $empty = [
            'total_purchase_value' => 0.0,
            'total_sale_value' => 0.0,
            'stock_kg' => 0.0,
        ];
        if (! Schema::hasTable('raw_material_lots')) {
            return $empty;
        }

        $query = DB::table('raw_material_lots')
            ->where('raw_material_lots.atelier_id', $atelierId)
            ->where('raw_material_lots.remaining_kg', '>', 0);

        if (Schema::hasTable('raw_materials')) {
            $query->leftJoin('raw_materials', 'raw_materials.id', '=', 'raw_material_lots.raw_material_id')
                ->selectRaw('SUM(raw_material_lots.remaining_kg * raw_material_lots.price_per_kg) as total_purchase_value')
                ->selectRaw('SUM(raw_material_lots.remaining_kg * COALESCE(raw_materials.sale_price, 0)) as total_sale_value')
                ->selectRaw('SUM(raw_material_lots.remaining_kg) as stock_kg');
        } else {
            $query->selectRaw('SUM(remaining_kg * price_per_kg) as total_purchase_value')
                ->selectRaw('0 as total_sale_value')
                ->selectRaw('SUM(remaining_kg) as stock_kg');
        }

        $row = $query->first();

        return [
            'total_purchase_value' => round((float) ($row->total_purchase_value ?? 0), 2),
            'total_sale_value' => round((float) ($row->total_sale_value ?? 0), 2),
            'stock_kg' => round((float) ($row->stock_kg ?? 0), 3),
        ];
    }

    private function getExpensesStatistics(int $atelierId)
    {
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

        return [
            'total_expenses' => (float) $totalExpenses + $totalManualPurchases,
            'total_current_expenses' => (float) $totalCurrentExpenses + $totalManualPurchases,
            'total_capital_expenses' => (float) $totalCapitalExpenses,
            'total_manual_purchases' => $totalManualPurchases,
            'total_manual_sales' => $totalManualSales,
            'customer_credit_expenses' => CustomerCreditExpenseService::sumForAtelier($atelierId),
            'expenses_by_user' => $expensesByUser,
        ];
    }
}
