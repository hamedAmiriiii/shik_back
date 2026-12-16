<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InvoiceItem extends Model
{
    protected $fillable = [
        'invoice_id',
        'title',
        'unit_price',
        'quantity',
        'unit_type',
        'stock_target',
        'total',
        'vat_mode',
        'vat_percent',
        'vat_amount',
        'discount_amount',
        'sort_order',
    ];

    public const STOCK_PRODUCT = 'product';

    public const STOCK_CONSUMABLE = 'consumable';

    public const STOCK_RAW = 'raw';

    /** فاکتور معمولی سابق؛ به دارایی سرمایه‌ای می‌رود و وارد انبار نمی‌شود */
    public const STOCK_CAPITAL = 'capital';

    /** هزینهٔ جاری؛ وارد انبار نمی‌شود */
    public const STOCK_EXPENSE = 'expense';

    /**
     * انواعی که موجودی انبار را عوض می‌کنند.
     *
     * @return list<string>
     */
    public static function stockTargets(): array
    {
        return [self::STOCK_PRODUCT, self::STOCK_CONSUMABLE, self::STOCK_RAW];
    }

    /**
     * انواع قابل ثبت روی قلم، شامل سرمایه و هزینه.
     *
     * @return list<string>
     */
    public static function postingTargets(): array
    {
        return [
            self::STOCK_CAPITAL,
            self::STOCK_EXPENSE,
            self::STOCK_PRODUCT,
            self::STOCK_CONSUMABLE,
            self::STOCK_RAW,
        ];
    }

    /**
     * نوع انبار این قلم؛ اگر روی قلم نباشد از نوع کل فاکتور (فاکتورهای قدیمی) ارث می‌برد.
     * سرمایه/هزینه صریح‌اند و نباید با stock_target انبار فاکتور یا لات‌ها بازنویسی شوند.
     */
    public function resolvedStockTarget(?string $invoiceTarget = null): ?string
    {
        $own = is_string($this->stock_target) ? trim($this->stock_target) : '';
        if ($own === 'normal') {
            $own = self::STOCK_CAPITAL;
        }
        if (in_array($own, self::stockTargets(), true)) {
            return $own;
        }
        // سرمایه یا هزینه روی قلم ثبت شده؛ دیگر از نوع انبار فاکتور ارث نبر
        if (in_array($own, self::postingTargets(), true)) {
            return null;
        }

        $fallback = is_string($invoiceTarget) ? trim($invoiceTarget) : '';
        if (in_array($fallback, self::stockTargets(), true)) {
            return $fallback;
        }

        return null;
    }

    /**
     * نوع حسابداری قلم. قلم بدون نوع و فاکتور کلی = سرمایه.
     */
    public function postingKind(?string $invoiceTarget = null): string
    {
        $own = is_string($this->stock_target) ? trim($this->stock_target) : '';
        if ($own === 'normal') {
            $own = self::STOCK_CAPITAL;
        }
        if (in_array($own, self::postingTargets(), true)) {
            return $own;
        }

        $inherited = $this->resolvedStockTarget($invoiceTarget);

        return $inherited ?? self::STOCK_CAPITAL;
    }

    public static function postingEventKey(string $kind): string
    {
        return 'invoice.item.'.$kind;
    }

    public static function postingLabel(string $kind): string
    {
        return match ($kind) {
            self::STOCK_EXPENSE => 'هزینه',
            self::STOCK_PRODUCT => 'کالای فروش',
            self::STOCK_CONSUMABLE => 'مواد مصرفی',
            self::STOCK_RAW => 'کالای اولیه',
            default => 'سرمایه',
        };
    }

    protected $casts = [
        'unit_price' => 'decimal:2',
        'quantity' => 'decimal:3',
        'total' => 'decimal:2',
        'vat_percent' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function rawMaterialLots(): HasMany
    {
        return $this->hasMany(RawMaterialLot::class);
    }
}
