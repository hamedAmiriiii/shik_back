<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    public const UNIT_PIECE = 'piece';

    public const UNIT_KG = 'kg';

    public const UNIT_METER = 'meter';

    public const DEFAULT_DISPLAY_ORDER = 50;

    protected $fillable = ["name", "description", "display_order", "price_buy", "quantity", "unit_type", "barcode", "sale_price", "purchase_price", "purchased_on", "original_sale_price", "sizes", "colors", "manufacturer_id", "atelier_id", "is_active"];

    protected $casts = [
        'purchased_on' => 'date:Y-m-d',
        'purchase_price' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'original_sale_price' => 'decimal:2',
        'quantity' => 'decimal:3',
        'display_order' => 'integer',
        'sizes' => 'array',
        'colors' => 'array',
        'is_active' => 'boolean',
    ];

    public function scopeActive($query)
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('products', 'is_active')) {
            return $query;
        }

        return $query->where('products.is_active', true);
    }

    public function isActive(): bool
    {
        if (! array_key_exists('is_active', $this->attributes)) {
            return true;
        }

        return (bool) $this->attributes['is_active'];
    }

    public function isWeightBased(): bool
    {
        return in_array($this->unit_type ?? self::UNIT_PIECE, [self::UNIT_KG, self::UNIT_METER], true);
    }

    public function scopeFilterByPrice($query, $minPrice, $maxPrice)
    {
        return $query->whereBetween('sale_price', [$minPrice, $maxPrice]);
    }

    /**
     * عکس‌های این محصول
     */
    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('order');
    }

    /**
     * کتگوری‌های این محصول
     */
    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    /**
     * تولیدکننده این محصول
     */
    public function manufacturer()
    {
        return $this->belongsTo(Manufacturer::class);
    }
}


