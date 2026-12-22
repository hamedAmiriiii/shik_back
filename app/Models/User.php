<?php

namespace App\Models;

use App\Support\ProjectType;
use App\Tools\QueryTools;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, QueryTools;

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'name', 'last_name', 'national_code', 'phone', 'atelier_id', 'project_type', 'shop_staff_role', 'password', 'gender',
        'personality_image', 'birth_certificate', 'national_cart' , 'tech_certificate', 'city_id',
        'referral_code', 'referral_dashboard_token', 'referral_balance',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'referral_dashboard_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'referral_balance' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::created(function (User $user) {
            \App\Services\ShopReferralService::ensureReferralIdentity($user);
        });
    }

    const USER_GENDER = [
        1 => "مرد",
        2 => "زن",
    ];

    const USER_GENDER_KEY = [
        "مرد" => 1,
        "زن" => 2,
    ];

    const USER_TYPE = [
        1 => "ادمین",
        2 => "فروشگاه",
        3 => "فیلم بردار",
        4 => "عکاس",
        5 => "فیلم بردار هوایی",
    ];

    const USER_TYPE_KEY = [
        "ادمین" => 1,
        "فروشگاه" => 2,
        "فیلم بردار" => 3,
        "عکاس" => 4,
        "فیلم بردار هوایی" => 5,
    ];

    public function getPersonalityImageAttribute($value): string
    {
        return Storage::url($value);
    }

    public function getBirthCertificateAttribute($value): string
    {
        return Storage::url($value);
    }

    public function getTechCertificateAttribute($value): string
    {
        return Storage::url($value);
    }

    public function getNationalCartAttribute($value): string
    {
        return Storage::url($value);
    }

    public function atelier()
    {
        return $this->belongsTo(Atelier::class);
    }

    public function shopEmployee(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ShopEmployee::class);
    }

    /**
     * نام قابل‌نمایش برای فروشنده / ثبت‌کننده هزینه و برگشت.
     * اگر name خالی باشد از نام کارمند یا شماره موبایل استفاده می‌شود.
     */
    public function shopDisplayName(): string
    {
        $name = trim((string) ($this->attributes['name'] ?? ''));
        $last = trim((string) ($this->attributes['last_name'] ?? ''));
        if (in_array($last, ['—', '–', '-', 'ـ'], true)) {
            $last = '';
        }
        $full = trim($name.($last !== '' ? ' '.$last : ''));
        if ($full !== '' && $full !== '—') {
            return mb_substr($full, 0, 120);
        }

        $this->loadMissing('shopEmployee');
        $emp = trim((string) ($this->shopEmployee->name ?? ''));
        if ($emp !== '') {
            return mb_substr($emp, 0, 120);
        }

        $phone = trim((string) ($this->attributes['phone'] ?? ''));
        if ($phone !== '') {
            return $phone;
        }

        return '';
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    /**
     * The roles that belong to the user.
     */
    public function roles(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withPivot('status');
    }

    /**
     * Check if user has a specific role
     *
     * @param string $roleName
     * @return bool
     */
    public function hasRole($roleName)
    {
        return $this->roles()->where('name', $roleName)->exists();
    }

    public function referredShops()
    {
        return $this->hasMany(ShopReferral::class, 'referrer_user_id');
    }

    public function projectType(): string
    {
        return ProjectType::normalize($this->project_type ?? null);
    }

    public function isOilProject(): bool
    {
        return $this->projectType() === ProjectType::OIL;
    }

    public function isSenfProject(): bool
    {
        return $this->projectType() === ProjectType::SENF;
    }
}
