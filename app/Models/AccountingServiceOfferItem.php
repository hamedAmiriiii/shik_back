<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingServiceOfferItem extends Model
{
    protected $fillable = [
        'offer_id',
        'addon_id',
        'title',
        'price_rial',
        'sort_order',
    ];

    protected $casts = [
        'price_rial' => 'integer',
        'sort_order' => 'integer',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(AccountingServiceOffer::class, 'offer_id');
    }
}
