<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Morilog\Jalali\Jalalian;

class PurchaseDebtPayment extends Model
{
    protected $fillable = [
        'purchase_id',
        'shop_account_id',
        'cheque_id',
        'employee_payroll_item_id',
        'card_amount',
        'cash_amount',
        'cheque_amount',
        'payroll_deduction_amount',
        'note',
        'settlement_batch_id',
        'paid_at',
    ];

    protected $casts = [
        'card_amount' => 'decimal:2',
        'cash_amount' => 'decimal:2',
        'cheque_amount' => 'decimal:2',
        'payroll_deduction_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    protected $appends = [
        'amount',
        'paid_at_jalali',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function shopAccount()
    {
        return $this->belongsTo(ShopAccount::class);
    }

    public function cheque()
    {
        return $this->belongsTo(Cheque::class);
    }

    public function payrollItem()
    {
        return $this->belongsTo(EmployeePayrollItem::class, 'employee_payroll_item_id');
    }

    public function getAmountAttribute(): float
    {
        return round(
            (float) $this->card_amount
            + (float) $this->cash_amount
            + (float) ($this->cheque_amount ?? 0)
            + (float) ($this->payroll_deduction_amount ?? 0),
            2
        );
    }

    public function getPaidAtJalaliAttribute(): ?string
    {
        $paidAt = $this->getRawOriginal('paid_at') ?: $this->paid_at;
        if (! $paidAt) {
            return null;
        }

        return Jalalian::fromCarbon(\Carbon\Carbon::parse($paidAt)->setTimezone('Asia/Tehran'))
            ->format('Y-m-d H:i:s');
    }
}
