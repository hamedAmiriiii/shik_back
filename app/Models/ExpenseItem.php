<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseItem extends Model
{
    protected $fillable = [
        'expense_id',
        'title',
        'unit_price',
        'quantity',
        'unit_type',
        'total',
        'vat_mode',
        'vat_percent',
        'vat_amount',
        'discount_amount',
        'accounting_account_id',
        'sort_order',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'quantity' => 'decimal:3',
        'total' => 'decimal:2',
        'vat_percent' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function accountingAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'accounting_account_id');
    }

    public function linePayable(): float
    {
        return round(max(0, (float) $this->total + (float) ($this->vat_amount ?? 0) - (float) ($this->discount_amount ?? 0)), 2);
    }
}
