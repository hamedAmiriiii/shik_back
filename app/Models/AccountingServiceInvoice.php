<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingServiceInvoice extends Model
{
    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PAID = 'paid';

    public const STATUS_WAIVED = 'waived';

    protected $fillable = [
        'atelier_id',
        'contract_id',
        'period_key',
        'period_label',
        'amount_rial',
        'due_on',
        'status',
        'gateway_payment_id',
        'paid_at',
    ];

    protected $casts = [
        'amount_rial' => 'integer',
        'due_on' => 'date',
        'paid_at' => 'datetime',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(AccountingServiceContract::class, 'contract_id');
    }

    public function atelier(): BelongsTo
    {
        return $this->belongsTo(Atelier::class);
    }

    public function isPayable(): bool
    {
        return $this->status === self::STATUS_UNPAID && (int) $this->amount_rial >= 1000;
    }
}
