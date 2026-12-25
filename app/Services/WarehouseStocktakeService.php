<?php

namespace App\Services;

use App\Models\ConsumableMaterial;
use App\Models\ConsumableMaterialLot;
use App\Models\ProducedGood;
use App\Models\Product;
use App\Models\Production;
use App\Models\RawMaterial;
use App\Models\RawMaterialLot;
use App\Tools\ProductQuantityTools;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use RuntimeException;

class WarehouseStocktakeService
{
    public const WAREHOUSE_PRODUCT = 'product';

    public const WAREHOUSE_RAW = 'raw';

    public const WAREHOUSE_PRODUCED_FINAL = 'produced_final';

    public const WAREHOUSE_PRODUCED_SEMI = 'produced_semi';

    public const WAREHOUSE_CONSUMABLE = 'consumable';

    /** @var RawMaterialFifoService */
    private $rawFifo;

    /** @var ConsumableFifoService */
    private $consumableFifo;

    public function __construct(
        RawMaterialFifoService $rawFifo,
        ConsumableFifoService $consumableFifo
    ) {
        $this->rawFifo = $rawFifo;
        $this->consumableFifo = $consumableFifo;
    }

    /**
     * @return list<string>
     */
    public static function warehouses(): array
    {
        return [
            self::WAREHOUSE_PRODUCT,
            self::WAREHOUSE_RAW,
            self::WAREHOUSE_PRODUCED_FINAL,
            self::WAREHOUSE_PRODUCED_SEMI,
            self::WAREHOUSE_CONSUMABLE,
        ];
    }

    /**
     * آمار تولید هفتهٔ جاری برای کالای آماده و نیمه‌آماده.
     * هفته از شنبه شروع می‌شود. تعدیل انبارگردانی جزو تولید حساب نمی‌شود.
     *
     * @return array<string, mixed>
     */
    public function productionWeekReport(int $atelierId, int $weekOffset = 0): array
    {
        $weekOffset = max(-52, min(0, $weekOffset));
        $today = Carbon::now('Asia/Tehran')->startOfDay();
        $daysSinceSaturday = ($today->dayOfWeek + 1) % 7;
        $weekStart = $today->copy()->subDays($daysSinceSaturday)->addWeeks($weekOffset);
        $weekEnd = $weekStart->copy()->addDays(6);

        $dayNames = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $date = $weekStart->copy()->addDays($i);
            $days[] = [
                'key' => $date->toDateString(),
                'label' => $dayNames[$i],
                'date' => $date->toDateString(),
                'date_jalali' => Jalalian::fromCarbon($date)->format('Y/m/d'),
            ];
        }

        $empty = [
            'week_offset' => $weekOffset,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'week_start_jalali' => Jalalian::fromCarbon($weekStart)->format('Y/m/d'),
            'week_end_jalali' => Jalalian::fromCarbon($weekEnd)->format('Y/m/d'),
            'days' => $days,
            'rows' => [],
        ];

        if (! Schema::hasTable('produced_goods') || ! Schema::hasTable('productions')) {
            return $empty;
        }

        $goods = ProducedGood::query()
            ->where('atelier_id', $atelierId)
            ->orderBy('name')
            ->get();

        $qtyByGoodDay = [];
        $productions = Production::query()
            ->where('atelier_id', $atelierId)
            ->whereBetween('created_at', [
                $weekStart->copy()->startOfDay()->toDateTimeString(),
                $weekEnd->copy()->endOfDay()->toDateTimeString(),
            ])
            ->get(['produced_good_id', 'quantity_kg', 'note', 'created_at']);

        foreach ($productions as $production) {
            $note = trim((string) ($production->note ?? ''));
            if ($note !== '' && mb_strpos($note, 'انبارگردانی') === 0) {
                continue;
            }
            $goodId = (int) $production->produced_good_id;
            $day = Carbon::parse($production->created_at)->timezone('Asia/Tehran')->toDateString();
            if (! isset($qtyByGoodDay[$goodId])) {
                $qtyByGoodDay[$goodId] = [];
            }
            $qtyByGoodDay[$goodId][$day] = ($qtyByGoodDay[$goodId][$day] ?? 0) + (float) $production->quantity_kg;
        }

        $rows = [];
        foreach ($goods as $good) {
            $dayQty = [];
            $total = 0.0;
            foreach ($days as $day) {
                $qty = round((float) ($qtyByGoodDay[(int) $good->id][$day['key']] ?? 0), 6);
                $dayQty[] = $qty;
                $total += $qty;
            }
            $rows[] = [
                'id' => (int) $good->id,
                'name' => (string) $good->name,
                'kind' => $good->isFinalProduct() ? 'final' : 'semi',
                'kind_label' => $good->isFinalProduct() ? 'آماده' : 'نیمه‌آماده',
                'unit_type' => $good->unitType(),
                'unit_label' => $good->unitLabelFa(),
                'days' => $dayQty,
                'total' => round($total, 6),
            ];
        }

        usort($rows, function ($a, $b) {
            if ($a['kind'] !== $b['kind']) {
                return $a['kind'] === 'final' ? -1 : 1;
            }

            return strcmp((string) $a['name'], (string) $b['name']);
        });

        $empty['rows'] = $rows;

        return $empty;
    }

    /**
     * اعمال انبارگردانی: موجودی واقعی را با سیستم هم‌تراز می‌کند.
     *
     * فقط موجودی عملیاتی عوض می‌شود؛ سند حسابداری / ضایعات / برداشت ثبت نمی‌شود.
     * (برای هم‌تراز کردن پایهٔ انبار وقتی فروش/تولید قبلی ناقص ثبت شده.)
     *
     * کاهش: کم کردن remaining از لات‌ها/بچ‌ها به‌صورت FIFO
     * افزایش: لات/بچ تعدیل با آخرین بهای واحد (بدون فاکتور خرید)
     *
     * @param  list<array{warehouse: string, id: int, actual_qty: float|int|string}>  $rows
     * @return array{
     *   applied: int,
     *   skipped: int,
     *   increases: int,
     *   decreases: int,
     *   results: list<array<string, mixed>>,
     *   errors: list<array<string, mixed>>
     * }
     */
    public function apply(int $atelierId, array $rows, ?string $note = null): array
    {
        $note = trim((string) ($note ?: 'انبارگردانی'));
        if ($note === '') {
            $note = 'انبارگردانی';
        }

        $applied = 0;
        $skipped = 0;
        $increases = 0;
        $decreases = 0;
        $results = [];
        $errors = [];

        foreach ($rows as $index => $row) {
            $lineNo = $index + 1;
            try {
                $warehouse = (string) ($row['warehouse'] ?? '');
                $id = (int) ($row['id'] ?? 0);
                if (! in_array($warehouse, self::warehouses(), true) || $id <= 0) {
                    throw new RuntimeException('کد انبار یا شناسه نامعتبر است.');
                }
                if (! array_key_exists('actual_qty', $row) || $row['actual_qty'] === null || $row['actual_qty'] === '') {
                    $skipped++;
                    continue;
                }

                $actual = round((float) $row['actual_qty'], 3);
                if ($actual < 0) {
                    throw new RuntimeException('موجودی واقعی نمی‌تواند منفی باشد.');
                }

                $outcome = DB::transaction(function () use ($atelierId, $warehouse, $id, $actual, $note) {
                    return $this->applyOne($atelierId, $warehouse, $id, $actual, $note);
                });

                if ($outcome['status'] === 'skipped') {
                    $skipped++;
                } else {
                    $applied++;
                    if ($outcome['delta'] > 0) {
                        $increases++;
                    } elseif ($outcome['delta'] < 0) {
                        $decreases++;
                    }
                }
                $results[] = array_merge(['line' => $lineNo], $outcome);
            } catch (RuntimeException $e) {
                $errors[] = [
                    'line' => $lineNo,
                    'warehouse' => $row['warehouse'] ?? null,
                    'id' => $row['id'] ?? null,
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $errors[] = [
                    'line' => $lineNo,
                    'warehouse' => $row['warehouse'] ?? null,
                    'id' => $row['id'] ?? null,
                    'message' => 'خطای غیرمنتظره در اعمال انبارگردانی.',
                ];
            }
        }

        return [
            'applied' => $applied,
            'skipped' => $skipped,
            'increases' => $increases,
            'decreases' => $decreases,
            'results' => $results,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyOne(int $atelierId, string $warehouse, int $id, float $actual, string $note): array
    {
        if ($warehouse === self::WAREHOUSE_PRODUCT) {
            return $this->applyProduct($atelierId, $id, $actual, $note);
        }
        if ($warehouse === self::WAREHOUSE_RAW) {
            return $this->applyRaw($atelierId, $id, $actual, $note);
        }
        if ($warehouse === self::WAREHOUSE_CONSUMABLE) {
            return $this->applyConsumable($atelierId, $id, $actual, $note);
        }

        $expectFinal = $warehouse === self::WAREHOUSE_PRODUCED_FINAL;

        return $this->applyProduced($atelierId, $id, $actual, $note, $expectFinal);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyProduct(int $atelierId, int $id, float $actual, string $note): array
    {
        $product = Product::query()
            ->where('atelier_id', $atelierId)
            ->where('id', $id)
            ->lockForUpdate()
            ->first();
        if (! $product) {
            throw new RuntimeException('کالای عادی یافت نشد.');
        }

        $unitType = $product->unit_type ?? Product::UNIT_PIECE;
        $quantityError = ProductQuantityTools::validateProductStockQuantity($actual, $unitType);
        if ($quantityError) {
            throw new RuntimeException($quantityError);
        }

        $actual = ProductQuantityTools::normalize($actual, $unitType);
        $system = ProductQuantityTools::normalize($product->quantity, $unitType);
        $delta = round($actual - $system, 3);
        if (abs($delta) < 0.001) {
            return $this->skippedResult(self::WAREHOUSE_PRODUCT, $id, (string) $product->name, $system, $actual);
        }

        $product->quantity = $actual;
        $product->save();

        return $this->appliedResult(self::WAREHOUSE_PRODUCT, $id, (string) $product->name, $system, $actual, $delta, $actual);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyRaw(int $atelierId, int $id, float $actual, string $note): array
    {
        $material = RawMaterial::query()
            ->where('atelier_id', $atelierId)
            ->where('id', $id)
            ->first();
        if (! $material) {
            throw new RuntimeException('ماده اولیه یافت نشد.');
        }
        if ($material->isPieceUnit() && ! ProductQuantityTools::isWholeNumber($actual)) {
            throw new RuntimeException('موجودی واقعی «'.$material->name.'» باید عدد صحیح باشد.');
        }

        $this->rawFifo->attachStock($material);
        $system = round((float) $material->getAttribute('stock_kg'), 3);
        $delta = round($actual - $system, 3);
        if (abs($delta) < 0.001) {
            return $this->skippedResult(self::WAREHOUSE_RAW, $id, $material->name, $system, $actual);
        }

        if ($delta < 0) {
            $this->decreaseRawLots($material, abs($delta));
        } else {
            $price = $this->rawUnitCost($material);
            RawMaterialLot::create([
                'atelier_id' => $atelierId,
                'raw_material_id' => $material->id,
                'quantity_kg' => $delta,
                'remaining_kg' => $delta,
                'price_per_kg' => $price,
                'purchased_at' => now(),
                'note' => $note,
            ]);
        }

        $fresh = $material->fresh();
        $this->rawFifo->attachStock($fresh);
        $after = round((float) $fresh->getAttribute('stock_kg'), 3);

        return $this->appliedResult(self::WAREHOUSE_RAW, $id, $material->name, $system, $actual, $delta, $after);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyConsumable(int $atelierId, int $id, float $actual, string $note): array
    {
        $this->consumableFifo->assertTablesReady();

        $material = ConsumableMaterial::query()
            ->where('atelier_id', $atelierId)
            ->where('id', $id)
            ->first();
        if (! $material) {
            throw new RuntimeException('ماده مصرفی یافت نشد.');
        }
        if ($material->isPieceUnit() && ! ProductQuantityTools::isWholeNumber($actual)) {
            throw new RuntimeException('موجودی واقعی «'.$material->name.'» باید عدد صحیح باشد.');
        }

        $this->consumableFifo->attachStock($material);
        $system = round((float) $material->getAttribute('stock'), 3);
        $delta = round($actual - $system, 3);
        if (abs($delta) < 0.001) {
            return $this->skippedResult(self::WAREHOUSE_CONSUMABLE, $id, $material->name, $system, $actual);
        }

        if ($delta < 0) {
            $this->decreaseConsumableLots($material, abs($delta));
        } else {
            $unitCost = $this->consumableFifo->lastUnitCost($material) ?? 0.0;
            ConsumableMaterialLot::create([
                'atelier_id' => $atelierId,
                'consumable_material_id' => $material->id,
                'quantity' => $delta,
                'remaining' => $delta,
                'unit_cost' => round((float) $unitCost, 2),
                'purchased_at' => now(),
                'note' => $note,
            ]);
        }

        $fresh = $material->fresh();
        $this->consumableFifo->attachStock($fresh);
        $after = round((float) $fresh->getAttribute('stock'), 3);

        return $this->appliedResult(self::WAREHOUSE_CONSUMABLE, $id, $material->name, $system, $actual, $delta, $after);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyProduced(int $atelierId, int $id, float $actual, string $note, bool $expectFinal): array
    {
        $good = ProducedGood::query()
            ->where('atelier_id', $atelierId)
            ->where('id', $id)
            ->first();
        if (! $good) {
            throw new RuntimeException('کالای تولیدی یافت نشد.');
        }

        $isFinal = $good->isFinalProduct();
        if ($expectFinal && ! $isFinal) {
            throw new RuntimeException('«'.$good->name.'» نیمه‌آماده است؛ کد انبار produced_semi را بگذارید.');
        }
        if (! $expectFinal && $isFinal) {
            throw new RuntimeException('«'.$good->name.'» آماده است؛ کد انبار produced_final را بگذارید.');
        }
        if ($good->isPieceUnit() && ! ProductQuantityTools::isWholeNumber($actual)) {
            throw new RuntimeException('موجودی واقعی «'.$good->name.'» باید عدد صحیح باشد.');
        }

        $warehouse = $expectFinal ? self::WAREHOUSE_PRODUCED_FINAL : self::WAREHOUSE_PRODUCED_SEMI;
        $system = round((float) Production::query()
            ->where('produced_good_id', $good->id)
            ->sum('remaining_kg'), 3);
        $delta = round($actual - $system, 3);
        if (abs($delta) < 0.001) {
            return $this->skippedResult($warehouse, $id, $good->name, $system, $actual);
        }

        if ($delta < 0) {
            $this->decreaseProducedBatches($good, abs($delta));
        } else {
            $costPerKg = $this->producedUnitCost($good);
            Production::create([
                'atelier_id' => $atelierId,
                'produced_good_id' => $good->id,
                'quantity_kg' => $delta,
                'remaining_kg' => $delta,
                'total_cost' => round($delta * $costPerKg, 2),
                'cost_per_kg' => $costPerKg,
                'note' => $note,
            ]);
        }

        $after = round((float) Production::query()
            ->where('produced_good_id', $good->id)
            ->sum('remaining_kg'), 3);

        return $this->appliedResult($warehouse, $id, $good->name, $system, $actual, $delta, $after);
    }

    private function decreaseRawLots(RawMaterial $material, float $needKg): void
    {
        $plan = $this->rawFifo->plan($material, $needKg, true);
        if ($plan['shortage_kg'] > 0) {
            throw new RuntimeException(
                'موجودی «'.$material->name.'» کافی نیست. کمبود: '.$plan['shortage_kg'].' '.$material->unitLabelFa().'.'
            );
        }

        foreach ($plan['slices'] as $slice) {
            /** @var RawMaterialLot $lot */
            $lot = $slice['lot'];
            $left = round((float) $lot->remaining_kg - (float) $slice['quantity_kg'], 3);
            if ($left < 0) {
                throw new RuntimeException('موجودی لات همزمان تغییر کرده است. دوباره تلاش کنید.');
            }
            $lot->remaining_kg = $left;
            $lot->save();
        }
    }

    private function decreaseConsumableLots(ConsumableMaterial $material, float $needQty): void
    {
        $plan = $this->consumableFifo->plan($material, $needQty, true);
        if ($plan['shortage'] > 0) {
            throw new RuntimeException(
                'موجودی «'.$material->name.'» کافی نیست. کمبود: '.$plan['shortage'].'.'
            );
        }

        foreach ($plan['slices'] as $slice) {
            /** @var ConsumableMaterialLot $lot */
            $lot = $slice['lot'];
            $left = round((float) $lot->remaining - (float) $slice['quantity'], 3);
            if ($left < 0) {
                throw new RuntimeException('موجودی لات همزمان تغییر کرده است. دوباره تلاش کنید.');
            }
            $lot->remaining = $left;
            $lot->save();
        }
    }

    private function decreaseProducedBatches(ProducedGood $good, float $needKg): void
    {
        $plan = $this->rawFifo->planProducedGood($good, $needKg, true);
        if ($plan['shortage_kg'] > 0) {
            throw new RuntimeException(
                'موجودی «'.$good->name.'» کافی نیست. کمبود: '.$plan['shortage_kg'].' '.$good->unitLabelFa().'.'
            );
        }

        foreach ($plan['slices'] as $slice) {
            /** @var Production $source */
            $source = $slice['production'];
            $left = round((float) $source->remaining_kg - (float) $slice['quantity_kg'], 3);
            if ($left < 0) {
                throw new RuntimeException('موجودی تولید همزمان تغییر کرده است. دوباره تلاش کنید.');
            }
            $source->remaining_kg = $left;
            $source->save();
        }
    }

    private function rawUnitCost(RawMaterial $material): float
    {
        $this->rawFifo->attachStock($material);
        $next = $material->getAttribute('next_price_per_kg');
        if ($next !== null && (float) $next >= 0) {
            return round((float) $next, 2);
        }

        $lot = RawMaterialLot::query()
            ->where('raw_material_id', $material->id)
            ->orderByDesc('purchased_at')
            ->orderByDesc('id')
            ->first();

        return $lot ? round((float) $lot->price_per_kg, 2) : 0.0;
    }

    private function producedUnitCost(ProducedGood $good): float
    {
        $last = Production::query()
            ->where('produced_good_id', $good->id)
            ->orderByDesc('id')
            ->first();
        if ($last) {
            return round((float) $last->cost_per_kg, 2);
        }

        $this->rawFifo->attachFifoCost($good, 1.0);

        return round((float) ($good->getAttribute('cost_per_kg') ?? 0), 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function skippedResult(string $warehouse, int $id, string $name, float $system, float $actual): array
    {
        return [
            'status' => 'skipped',
            'warehouse' => $warehouse,
            'id' => $id,
            'name' => $name,
            'system_qty' => $system,
            'actual_qty' => $actual,
            'delta' => 0.0,
            'after_qty' => $system,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function appliedResult(
        string $warehouse,
        int $id,
        string $name,
        float $system,
        float $actual,
        float $delta,
        float $after
    ): array {
        return [
            'status' => 'applied',
            'warehouse' => $warehouse,
            'id' => $id,
            'name' => $name,
            'system_qty' => $system,
            'actual_qty' => $actual,
            'delta' => $delta,
            'after_qty' => $after,
        ];
    }
}
