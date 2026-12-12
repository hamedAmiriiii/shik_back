<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingServiceContract extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'atelier_id',
        'offer_id',
        'contract_number',
        'contract_version',
        'monthly_fee_rial',
        'service_starts_on',
        'service_ends_on',
        'payment_day',
        'snapshot',
        'user_id',
        'phone',
        'method',
        'ip',
        'user_agent',
        'signed_at',
        'status',
    ];

    protected $casts = [
        'contract_number' => 'integer',
        'monthly_fee_rial' => 'integer',
        'payment_day' => 'integer',
        'service_starts_on' => 'date',
        'service_ends_on' => 'date',
        'snapshot' => 'array',
        'signed_at' => 'datetime',
    ];

    public function atelier(): BelongsTo
    {
        return $this->belongsTo(Atelier::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(AccountingServiceOffer::class, 'offer_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(AccountingServiceInvoice::class, 'contract_id')->orderBy('period_key');
    }
}
