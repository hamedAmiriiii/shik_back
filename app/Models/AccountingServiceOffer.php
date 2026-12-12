<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccountingServiceOffer extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_CONFIGURED = 'configured';

    public const STATUS_SIGNED = 'signed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_REQUESTED => 'درخواست‌شده',
        self::STATUS_CONFIGURED => 'تنظیم‌شده',
        self::STATUS_SIGNED => 'امضاشده',
        self::STATUS_CANCELLED => 'لغوشده',
    ];

    protected $fillable = [
        'atelier_id',
        'status',
        'base_fee_rial',
        'service_starts_on',
        'service_ends_on',
        'payment_day',
        'contract_number',
        'employer_name',
        'employer_national_id',
        'employer_address',
        'employer_phone',
        'admin_note',
        'requested_at',
        'configured_at',
        'requested_by_user_id',
        'configured_by_user_id',
    ];

    protected $casts = [
        'base_fee_rial' => 'integer',
        'payment_day' => 'integer',
        'contract_number' => 'integer',
        'service_starts_on' => 'date',
        'service_ends_on' => 'date',
        'requested_at' => 'datetime',
        'configured_at' => 'datetime',
    ];

    public function atelier(): BelongsTo
    {
        return $this->belongsTo(Atelier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountingServiceOfferItem::class, 'offer_id')->orderBy('sort_order')->orderBy('id');
    }

    public function contract(): HasOne
    {
        return $this->hasOne(AccountingServiceContract::class, 'offer_id');
    }

    public function monthlyTotalRial(): int
    {
        $base = (int) ($this->base_fee_rial ?? 0);
        $addons = (int) $this->items->sum('price_rial');

        return $base + $addons;
    }
}
