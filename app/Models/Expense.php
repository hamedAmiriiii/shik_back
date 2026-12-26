<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Models\Cheque;
use Morilog\Jalali\Jalalian;

class Expense extends Model
{
    use HasFactory;

    protected static function boot()
    {
        parent::boot();

        static::creating(function (Expense $expense) {
            if (! Schema::hasColumn('expenses', 'number') || $expense->number) {
                return;
            }

            $query = static::query();
            if ($expense->atelier_id) {
                $query->where('atelier_id', $expense->atelier_id);
            } else {
                $query->whereNull('atelier_id');
            }

            $expense->number = ((int) $query->lockForUpdate()->max('number')) + 1;
        });

        static::saving(function (Expense $expense) {
            \App\Services\ShopBeneficiaryService::assignUnknownIfEmpty($expense);
        });
    }

    protected $fillable = [
        'user_name', 'date', 'amount', 'vat_mode', 'vat_percent', 'vat_amount', 'discount_amount',
        'title', 'description', 'type', 'credit_source', 'credit_source_id',
        'atelier_id', 'accounting_account_id', 'beneficiary_id', 'shop_account_id',
        'payment_method', 'payment_status', 'paid_at', 'cheque_id', 'image_path',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
        'vat_percent' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'number' => 'integer',
    ];

    protected $appends = [
        'payment_method_label',
        'payment_status_label',
        'is_customer_credit',
        'payable_amount',
        'image_url',
        'has_items',
        'amount_source',
    ];

    public function getPayableAmountAttribute(): float
    {
        return \App\Services\PurchaseVatService::payableAmount($this);
    }

    /**
     * حسابی (فروشگاه یا تنخواه) که مبلغ از آن برداشت شده است.
     */
    public function shopAccount()
    {
        return $this->belongsTo(ShopAccount::class, 'shop_account_id');
    }

    /** حساب درخت که این هزینه به آن وصل شده. */
    public function accountingAccount()
    {
        return $this->belongsTo(AccountingAccount::class, 'accounting_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function getImageUrlAttribute(): ?string
    {
        $path = $this->attributes['image_path'] ?? null;
        if (! $path) {
            return null;
        }

        return Storage::url($path);
    }

    public function getHasItemsAttribute(): bool
    {
        return $this->hasLineItems();
    }

    public function getAmountSourceAttribute(): string
    {
        return $this->hasLineItems() ? 'items' : 'manual';
    }

    public function hasLineItems(): bool
    {
        if (! Schema::hasTable('expense_items')) {
            return false;
        }
        if ($this->relationLoaded('items')) {
            return $this->items->isNotEmpty();
        }

        return $this->items()->exists();
    }

    public function itemsSum(): float
    {
        if ($this->relationLoaded('items')) {
            return round((float) $this->items->sum('total'), 2);
        }

        return round((float) $this->items()->sum('total'), 2);
    }

    /**
     * کاربری که از او خرید شده (باشگاه مشتریان همین فروشگاه).
     */
    public function beneficiary()
    {
        return $this->belongsTo(UserShiksho::class, 'beneficiary_id');
    }

    public function cheque()
    {
        return $this->belongsTo(Cheque::class, 'cheque_id');
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        $method = $this->attributes['payment_method'] ?? 'account';
        if ($method === 'mixed' && $this->relationLoaded('payments')) {
            return \App\Services\DocumentPaymentService::mixedLabelFromMethods(
                $this->payments->pluck('method')->all()
            );
        }

        return \App\Services\DocumentPaymentService::methodLabel((string) $method);
    }

    public function getPaymentStatusLabelAttribute(): string
    {
        return \App\Services\DocumentPaymentService::statusLabel($this->attributes['payment_status'] ?? 'paid');
    }

    public function getIsCustomerCreditAttribute(): bool
    {
        return ! empty($this->attributes['credit_source'] ?? null);
    }

    public function payments()
    {
        return $this->hasMany(DocumentPayment::class)->orderBy('sort_order')->orderBy('id');
    }

    public function cheques()
    {
        return $this->hasMany(Cheque::class);
    }

    public function getDateAttribute($value): string
    {
        return Jalalian::fromDateTime($value)->format('Y-m-d');
    }

    public function getCreatedAtAttribute($value): string
    {
        if (!$value) {
            return null;
        }
        $carbon = \Carbon\Carbon::parse($value)->setTimezone('Asia/Tehran');
        return Jalalian::fromCarbon($carbon)->format('Y-m-d H:i:s');
    }

    public function getUpdatedAtAttribute($value): string
    {
        if (!$value) {
            return null;
        }
        $carbon = \Carbon\Carbon::parse($value)->setTimezone('Asia/Tehran');
        return Jalalian::fromCarbon($carbon)->format('Y-m-d H:i:s');
    }
}

