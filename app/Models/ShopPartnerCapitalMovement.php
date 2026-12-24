<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

class ShopPartnerCapitalMovement extends Model
{
    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    protected $fillable = [
        'atelier_id',
        'partner_id',
        'partner_name',
        'shop_account_id',
        'direction',
        'amount',
        'capital_before',
        'capital_after',
        'occurred_on',
        'user_name',
        'notes',
    ];

    protected $casts = [
        'atelier_id' => 'integer',
        'partner_id' => 'integer',
        'shop_account_id' => 'integer',
        'amount' => 'decimal:2',
        'capital_before' => 'decimal:2',
        'capital_after' => 'decimal:2',
        'occurred_on' => 'date',
    ];

    protected $appends = [
        'occurred_on_jalali',
    ];

    public static function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            $ready = Schema::hasTable('shop_partner_capital_movements');
        }

        return $ready;
    }

    public function atelier(): BelongsTo
    {
        return $this->belongsTo(Atelier::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(ShopPartner::class, 'partner_id');
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class, 'shop_account_id');
    }

    public function isIncoming(): bool
    {
        return $this->direction === self::DIRECTION_IN;
    }

    public function getOccurredOnJalaliAttribute(): ?string
    {
        if (! $this->occurred_on) {
            return null;
        }

        return Jalalian::fromCarbon($this->occurred_on)->format('Y-m-d');
    }
}
