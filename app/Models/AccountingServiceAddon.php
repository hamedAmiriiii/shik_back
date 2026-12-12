<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingServiceAddon extends Model
{
    protected $fillable = [
        'title',
        'price_rial',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'price_rial' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
