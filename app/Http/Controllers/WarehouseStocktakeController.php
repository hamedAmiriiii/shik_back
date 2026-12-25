<?php

namespace App\Http\Controllers;

use App\Services\WarehouseStocktakeService;
use Illuminate\Http\Request;

class WarehouseStocktakeController extends Controller
{
    public function productionWeek(Request $request, WarehouseStocktakeService $service)
    {
        $atelierId = $this->assertShopFeature(
            $request,
            \App\Services\ShopFeatureFlags::PRODUCED_GOODS,
            'کالای تولیدی برای این فروشگاه فعال نیست.'
        );

        $weekOffset = (int) $request->input('week', 0);

        return response()->json($service->productionWeekReport($atelierId, $weekOffset), 200);
    }

    public function apply(Request $request, WarehouseStocktakeService $service)
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'انبارگردانی فقط با حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        $fields = $request->validate([
            'note' => 'nullable|string|max:500',
            'rows' => 'required|array|min:1|max:5000',
            'rows.*.warehouse' => 'required|string|in:'.implode(',', WarehouseStocktakeService::warehouses()),
            'rows.*.id' => 'required|integer|min:1',
            'rows.*.actual_qty' => 'nullable|numeric|min:0',
        ]);

        $payloadRows = [];
        foreach ($fields['rows'] as $row) {
            if (! array_key_exists('actual_qty', $row) || $row['actual_qty'] === null || $row['actual_qty'] === '') {
                continue;
            }
            $payloadRows[] = [
                'warehouse' => (string) $row['warehouse'],
                'id' => (int) $row['id'],
                'actual_qty' => $row['actual_qty'],
            ];
        }

        if (count($payloadRows) === 0) {
            return response()->json([
                'message' => 'هیچ ردیفی با «موجودی واقعی» برای اعمال نیست.',
            ], 422);
        }

        $result = $service->apply($atelierId, $payloadRows, $fields['note'] ?? null);

        $status = count($result['errors']) > 0 && $result['applied'] === 0 ? 422 : 200;

        return response()->json([
            'message' => $result['applied'] > 0
                ? 'انبارگردانی اعمال شد.'
                : (count($result['errors']) > 0 ? 'انبارگردانی اعمال نشد.' : 'تغییری لازم نبود.'),
            'applied' => $result['applied'],
            'skipped' => $result['skipped'],
            'increases' => $result['increases'],
            'decreases' => $result['decreases'],
            'error_count' => count($result['errors']),
            'errors' => $result['errors'],
            'results' => $result['results'],
        ], $status);
    }
}
