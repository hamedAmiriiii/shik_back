<?php

namespace App\Services;

use App\Models\AccountingServiceAddon;
use App\Models\AccountingServiceContract;
use App\Models\AccountingServiceInvoice;
use App\Models\AccountingServiceOffer;
use App\Models\AccountingServiceOfferItem;
use App\Models\Atelier;
use App\Models\FormalInvoiceSellerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use RuntimeException;

/**
 * قرارداد خدمات حسابداری حضوری/نرم‌افزاری وبینو برای هر فروشگاه.
 */
class AccountingServiceContractService
{
    public const VERSION = '1';

    public const FIRST_CONTRACT_NUMBER = 1009;

    public const PROVIDER_NAME = 'وبینو';

    public const PROVIDER_ADDRESS = 'کرمان، بلوار جمهوری، حدفاصل فرهنگیان و شفا';

    public const PROVIDER_PHONE = '09399166196';

    public const PROVIDER_CARD = '5041721059095509';

    public const PROVIDER_BANK_NAME = 'وبینو به نمایندگی آقای حامد امیری';

    public static function tablesReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            $ready = Schema::hasTable('accounting_service_offers')
                && Schema::hasTable('accounting_service_contracts')
                && Schema::hasTable('accounting_service_invoices');
        }

        return $ready;
    }

    public static function formatRial(int $rial): string
    {
        return number_format(max(0, $rial), 0, '', ',').' ریال';
    }

    public static function formatToman(int $rial): string
    {
        $toman = (int) floor(max(0, $rial) / 10);

        return number_format($toman, 0, '', ',').' تومان';
    }

    public static function toJalaliDate(?\DateTimeInterface $date): ?string
    {
        if (! $date) {
            return null;
        }

        return Jalalian::fromDateTime($date)->format('Y/m/d');
    }

    /** پذیرش تاریخ شمسی (۱۴۰۵/۰۸/۲۳) یا میلادی (2026-11-14) → Y-m-d میلادی */
    public static function normalizeDateInput(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        $raw = str_replace(['/', '.'], '-', $raw);
        if (! preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m)) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        try {
            if ($year >= 1200 && $year <= 1600) {
                return Jalalian::fromFormat('Y-m-d', sprintf('%04d-%02d-%02d', $year, $month, $day))
                    ->toCarbon()
                    ->format('Y-m-d');
            }

            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** مبلغ ماهانه = بیس + جمع آیتم‌های اضافه */
    public function monthlyTotalForOffer(AccountingServiceOffer $offer): int
    {
        if (! $offer->relationLoaded('items')) {
            $offer->load('items');
        }

        return $offer->monthlyTotalRial();
    }

    public function nextContractNumber(): int
    {
        $maxOffer = (int) AccountingServiceOffer::query()->max('contract_number');
        $maxContract = Schema::hasTable('accounting_service_contracts')
            ? (int) AccountingServiceContract::query()->max('contract_number')
            : 0;
        $max = max($maxOffer, $maxContract);

        return max(self::FIRST_CONTRACT_NUMBER, $max + 1);
    }

    /**
     * درخواست سرویس توسط مدیر فروشگاه.
     */
    public function requestForShop(int $atelierId, User $user): AccountingServiceOffer
    {
        if (! self::tablesReady()) {
            throw new RuntimeException('جدول قرارداد حسابداری آماده نیست. SQL را اجرا کنید.');
        }

        $existing = AccountingServiceOffer::query()
            ->where('atelier_id', $atelierId)
            ->whereIn('status', [
                AccountingServiceOffer::STATUS_REQUESTED,
                AccountingServiceOffer::STATUS_CONFIGURED,
                AccountingServiceOffer::STATUS_SIGNED,
            ])
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            if ($existing->status === AccountingServiceOffer::STATUS_SIGNED) {
                throw new RuntimeException('برای این فروشگاه قرارداد فعال امضا شده است.');
            }

            return $existing->load('items');
        }

        $party = $this->resolvePartyDefaults($atelierId, $user);

        return AccountingServiceOffer::create([
            'atelier_id' => $atelierId,
            'status' => AccountingServiceOffer::STATUS_REQUESTED,
            'payment_day' => 24,
            'employer_name' => $party['employer_name'],
            'employer_national_id' => $party['employer_national_id'],
            'employer_address' => $party['employer_address'],
            'employer_phone' => $party['employer_phone'],
            'requested_at' => now(),
            'requested_by_user_id' => $user->id,
        ])->load('items');
    }

    /**
     * تنظیم قیمت و تاریخ شروع توسط ادمین.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array{addon_id?: int|null, title: string, price_rial: int, sort_order?: int}>  $items
     */
    public function configureOffer(AccountingServiceOffer $offer, array $data, array $items, User $admin): AccountingServiceOffer
    {
        if ($offer->status === AccountingServiceOffer::STATUS_SIGNED) {
            throw new RuntimeException('قرارداد امضاشده قابل ویرایش نیست.');
        }
        if ($offer->status === AccountingServiceOffer::STATUS_CANCELLED) {
            throw new RuntimeException('این درخواست لغو شده است.');
        }

        $base = (int) ($data['base_fee_rial'] ?? 0);
        if ($base < 0) {
            throw new RuntimeException('بیس هزینه نامعتبر است.');
        }
        if (empty($data['service_starts_on'])) {
            throw new RuntimeException('تاریخ شروع حسابداری را مشخص کنید.');
        }

        return DB::transaction(function () use ($offer, $data, $items, $admin, $base) {
            $contractNumber = $offer->contract_number;
            if (! $contractNumber) {
                $contractNumber = ! empty($data['contract_number'])
                    ? (int) $data['contract_number']
                    : $this->nextContractNumber();
            } elseif (! empty($data['contract_number'])) {
                $contractNumber = (int) $data['contract_number'];
            }

            $offer->update([
                'status' => AccountingServiceOffer::STATUS_CONFIGURED,
                'base_fee_rial' => $base,
                'service_starts_on' => $data['service_starts_on'],
                'service_ends_on' => $data['service_ends_on'] ?? null,
                'payment_day' => max(1, min(28, (int) ($data['payment_day'] ?? 24))),
                'contract_number' => $contractNumber,
                'employer_name' => $data['employer_name'] ?? $offer->employer_name,
                'employer_national_id' => $data['employer_national_id'] ?? $offer->employer_national_id,
                'employer_address' => $data['employer_address'] ?? $offer->employer_address,
                'employer_phone' => $data['employer_phone'] ?? $offer->employer_phone,
                'admin_note' => $data['admin_note'] ?? $offer->admin_note,
                'configured_at' => now(),
                'configured_by_user_id' => $admin->id,
            ]);

            AccountingServiceOfferItem::query()->where('offer_id', $offer->id)->delete();
            foreach (array_values($items) as $i => $row) {
                $title = trim((string) ($row['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                AccountingServiceOfferItem::create([
                    'offer_id' => $offer->id,
                    'addon_id' => isset($row['addon_id']) ? (int) $row['addon_id'] : null,
                    'title' => mb_substr($title, 0, 255),
                    'price_rial' => max(0, (int) ($row['price_rial'] ?? 0)),
                    'sort_order' => (int) ($row['sort_order'] ?? $i),
                ]);
            }

            return $offer->fresh(['items', 'atelier']);
        });
    }

    /**
     * امضای دیجیتال با OTP — ساخت قرارداد و فاکتورهای ماهانه.
     */
    public function acceptOffer(AccountingServiceOffer $offer, User $user, string $ip, ?string $userAgent): AccountingServiceContract
    {
        if ($offer->status !== AccountingServiceOffer::STATUS_CONFIGURED) {
            throw new RuntimeException('این پیشنهاد هنوز برای امضا آماده نیست.');
        }
        if ((int) $offer->atelier_id !== (int) $user->atelier_id) {
            throw new RuntimeException('این قرارداد متعلق به فروشگاه شما نیست.');
        }
        if (! $offer->service_starts_on || $offer->base_fee_rial === null) {
            throw new RuntimeException('تنظیمات قرارداد ناقص است.');
        }

        $offer->load('items', 'atelier');
        $monthly = $this->monthlyTotalForOffer($offer);
        if ($monthly < 1000) {
            throw new RuntimeException('مبلغ ماهانه قرارداد برای پرداخت معتبر نیست.');
        }

        return DB::transaction(function () use ($offer, $user, $ip, $userAgent, $monthly) {
            $locked = AccountingServiceOffer::query()->where('id', $offer->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== AccountingServiceOffer::STATUS_CONFIGURED) {
                throw new RuntimeException('وضعیت پیشنهاد تغییر کرده است.');
            }

            $snapshot = $this->buildSnapshot($locked, $user);
            $contract = AccountingServiceContract::create([
                'atelier_id' => $locked->atelier_id,
                'offer_id' => $locked->id,
                'contract_number' => (int) $locked->contract_number,
                'contract_version' => self::VERSION,
                'monthly_fee_rial' => $monthly,
                'service_starts_on' => $locked->service_starts_on,
                'service_ends_on' => $locked->service_ends_on,
                'payment_day' => (int) $locked->payment_day,
                'snapshot' => $snapshot,
                'user_id' => $user->id,
                'phone' => $user->phone,
                'method' => 'sms_otp',
                'ip' => $ip,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
                'signed_at' => now(),
                'status' => AccountingServiceContract::STATUS_ACTIVE,
            ]);

            $locked->update(['status' => AccountingServiceOffer::STATUS_SIGNED]);
            $this->generateInvoicesForContract($contract);

            return $contract->fresh(['invoices']);
        });
    }

    public function generateInvoicesForContract(AccountingServiceContract $contract): void
    {
        $start = Jalalian::fromDateTime($contract->service_starts_on);
        $end = $contract->service_ends_on
            ? Jalalian::fromDateTime($contract->service_ends_on)
            : (new Jalalian($start->getYear(), 12, 29));

        $cursor = new Jalalian($start->getYear(), $start->getMonth(), 1);
        $endMonth = new Jalalian($end->getYear(), $end->getMonth(), 1);
        $paymentDay = max(1, min(28, (int) $contract->payment_day));

        while ($cursor->toCarbon()->lte($endMonth->toCarbon())) {
            $periodKey = sprintf('%04d-%02d', $cursor->getYear(), $cursor->getMonth());
            $periodLabel = $cursor->format('Y/m');
            // روز پرداخت حداکثر ۲۸ است تا در همهٔ ماه‌های شمسی معتبر باشد
            $dueJalali = new Jalalian($cursor->getYear(), $cursor->getMonth(), $paymentDay);
            $dueOn = $dueJalali->toCarbon()->format('Y-m-d');

            AccountingServiceInvoice::query()->firstOrCreate(
                [
                    'contract_id' => $contract->id,
                    'period_key' => $periodKey,
                ],
                [
                    'atelier_id' => $contract->atelier_id,
                    'period_label' => $periodLabel,
                    'amount_rial' => (int) $contract->monthly_fee_rial,
                    'due_on' => $dueOn,
                    'status' => AccountingServiceInvoice::STATUS_UNPAID,
                ]
            );

            $cursor = $cursor->addMonths(1);
        }
    }

    public function markInvoicePaid(AccountingServiceInvoice $invoice, int $gatewayPaymentId): void
    {
        if ($invoice->status === AccountingServiceInvoice::STATUS_PAID) {
            return;
        }
        $invoice->update([
            'status' => AccountingServiceInvoice::STATUS_PAID,
            'gateway_payment_id' => $gatewayPaymentId,
            'paid_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolvePartyDefaults(int $atelierId, ?User $user = null): array
    {
        $atelier = Atelier::find($atelierId);
        $owner = $user;
        if (! $owner || (int) $owner->atelier_id !== $atelierId) {
            $owner = User::query()
                ->where('atelier_id', $atelierId)
                ->orderByRaw("CASE WHEN shop_staff_role = 'owner' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first();
        }

        $seller = Schema::hasTable('formal_invoice_seller_profiles')
            ? FormalInvoiceSellerProfile::query()->where('atelier_id', $atelierId)->first()
            : null;

        $employerName = trim(($owner->name ?? '').' '.($owner->last_name ?? ''));
        if ($seller && trim((string) $seller->legal_name) !== '') {
            $employerName = trim((string) $seller->legal_name);
        }

        return [
            'shop_name' => $atelier->name ?? null,
            'employer_name' => $employerName !== '' ? $employerName : null,
            'employer_national_id' => $seller->national_id
                ?? $owner->national_code
                ?? null,
            'employer_address' => $seller->address
                ?? $atelier->address
                ?? null,
            'employer_phone' => $seller->phone
                ?? $owner->phone
                ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSnapshot(AccountingServiceOffer $offer, ?User $user = null): array
    {
        $offer->loadMissing('items', 'atelier');
        $party = [
            'employer_name' => $offer->employer_name,
            'employer_national_id' => $offer->employer_national_id,
            'employer_address' => $offer->employer_address,
            'employer_phone' => $offer->employer_phone,
            'shop_name' => $offer->atelier->name ?? null,
        ];
        $monthly = $this->monthlyTotalForOffer($offer);

        return [
            'version' => self::VERSION,
            'contract_number' => $offer->contract_number,
            'provider' => [
                'name' => self::PROVIDER_NAME,
                'address' => self::PROVIDER_ADDRESS,
                'phone' => self::PROVIDER_PHONE,
                'bank_name' => self::PROVIDER_BANK_NAME,
                'card' => self::PROVIDER_CARD,
            ],
            'employer' => $party,
            'base_fee_rial' => (int) $offer->base_fee_rial,
            'items' => $offer->items->map(fn (AccountingServiceOfferItem $i) => [
                'title' => $i->title,
                'price_rial' => (int) $i->price_rial,
            ])->values()->all(),
            'monthly_fee_rial' => $monthly,
            'service_starts_on' => optional($offer->service_starts_on)->format('Y-m-d'),
            'service_starts_on_jalali' => self::toJalaliDate($offer->service_starts_on),
            'service_ends_on' => optional($offer->service_ends_on)->format('Y-m-d'),
            'service_ends_on_jalali' => self::toJalaliDate($offer->service_ends_on),
            'payment_day' => (int) $offer->payment_day,
            'signer_name' => $user ? trim(($user->name ?? '').' '.($user->last_name ?? '')) : null,
            'clauses' => $this->buildClauses($offer, $monthly),
        ];
    }

    /**
     * متن قرارداد ۱۲ ماده‌ای با جایگذاری قیمت و مشخصات فروشگاه.
     *
     * @return array<int, array{title: string, body: string, highlight?: bool}>
     */
    public function buildClauses(AccountingServiceOffer $offer, ?int $monthlyFeeRial = null): array
    {
        $offer->loadMissing('items', 'atelier');
        $monthly = $monthlyFeeRial ?? $this->monthlyTotalForOffer($offer);
        $startJ = self::toJalaliDate($offer->service_starts_on) ?: '…………';
        $endJ = self::toJalaliDate($offer->service_ends_on) ?: '…………';
        $paymentDay = (int) ($offer->payment_day ?: 24);
        $shop = $offer->atelier->name ?? '……………………';
        $employer = $offer->employer_name ?: '……………………';
        $nationalId = $offer->employer_national_id ?: '……………………';
        $address = $offer->employer_address ?: '……………………';
        $phone = $offer->employer_phone ?: '……………………';
        $contractNo = $offer->contract_number ?: '……';
        $monthlyLabel = self::formatRial($monthly).' ('.self::formatToman($monthly).')';

        $addonLines = '';
        foreach ($offer->items as $item) {
            $addonLines .= "\n• ".$item->title.': '.self::formatRial((int) $item->price_rial);
        }
        if ($addonLines === '') {
            $addonLines = "\n• مورد اضافه‌ای تعریف نشده است.";
        }

        return [
            [
                'title' => 'شماره و تاریخ قرارداد',
                'body' => "شماره قرارداد: {$contractNo}\nتاریخ قرارداد: {$startJ}\nاین قرارداد فی‌مابین طرفین زیر منعقد می‌گردد.",
            ],
            [
                'title' => 'ماده ۱ ـ مشخصات طرفین',
                'body' => "طرف اول: ارائه‌دهنده خدمات حسابداری\nنام مجموعه: ".self::PROVIDER_NAME."\nنشانی: ".self::PROVIDER_ADDRESS."\nشماره تماس: ".self::PROVIDER_PHONE."\nکه از این پس «مجری» نامیده می‌شود.\n\nطرف دوم: کارفرما\nنام شخص / شرکت: {$employer}\nنام فروشگاه: {$shop}\nشماره ملی / شناسه ملی: {$nationalId}\nنشانی: {$address}\nشماره تماس: {$phone}\nکه از این پس «کارفرما» نامیده می‌شود.",
            ],
            [
                'title' => 'ماده ۲ ـ موضوع قرارداد',
                'body' => 'ارائه خدمات حسابداری، مالی، کنترل و بررسی عملیات مالی و تهیه گزارش‌های مدیریتی کسب‌وکار کارفرما با استفاده از نرم‌افزار فروش و حسابداری وبینو و اسناد و مدارک ارائه‌شده توسط کارفرما.',
            ],
            [
                'title' => 'ماده ۳ ـ شرح خدمات مجری',
                'body' => "مجری متعهد می‌شود خدمات زیر را در طول مدت قرارداد ارائه نماید:\n۱. بررسی و کنترل کلیه فاکتورهای فروش و خرید.\n۲. ثبت و کنترل هزینه‌های روزانه و جاری فروشگاه.\n۳. بررسی و کنترل موجودی کالا و مغایرت‌های انبار.\n۴. بررسی حساب مشتریان و مانده بدهی و بستانکاری آن‌ها.\n۵. بررسی حساب تأمین‌کنندگان و بدهی‌های فروشگاه.\n۶. ثبت و کنترل دریافت‌ها و پرداخت‌های نقدی و غیرنقدی.\n۷. کنترل حساب‌های بانکی، چک‌های دریافتی و پرداختی.\n۸. بررسی مغایرت‌های مالی و اصلاح موارد قابل اصلاح با تأیید کارفرما.\n۹. تهیه گزارش سود و زیان فروشگاه.\n۱۰. تهیه گزارش گردش مالی و وضعیت درآمد و هزینه‌ها.\n۱۱. ارائه گزارش‌های دوره‌ای از وضعیت مالی کسب‌وکار.\n۱۲. ارائه مشاوره در زمینه بهبود فرآیندهای مالی و حسابداری فروشگاه.\n۱۳. بررسی و کنترل اطلاعات ثبت‌شده در نرم‌افزار وبینو.\nتبصره: خدمات مالیاتی، تهیه و ارسال اظهارنامه‌های مالیاتی، امور بیمه و حقوق و دستمزد، حضور در هیئت‌های مالیاتی و سایر خدمات تخصصی خارج از موارد فوق، نیازمند توافق و قرارداد جداگانه است.",
            ],
            [
                'title' => 'ماده ۴ ـ نحوه و زمان ارائه خدمات',
                'body' => "۱. مجری متعهد است به‌صورت حضوری، هفته‌ای ۲ الی ۳ روز در محل کسب‌وکار کارفرما حضور یابد.\n۲. روزها و ساعات حضور با هماهنگی قبلی طرفین تعیین می‌شود.\n۳. علاوه بر حضور فیزیکی، بررسی اطلاعات و تهیه گزارش‌های مالی از طریق نرم‌افزار وبینو انجام خواهد شد.\n۴. کارفرما موظف است در روزهای حضور مجری، اسناد و اطلاعات مورد نیاز را در اختیار وی قرار دهد.\n۵. در صورت نیاز به حضور بیشتر از تعداد روزهای توافق‌شده، طرفین درباره هزینه و شرایط آن توافق جداگانه خواهند کرد.",
            ],
            [
                'title' => 'ماده ۵ ـ مدت قرارداد',
                'body' => "مدت این قرارداد از تاریخ {$startJ} آغاز شده و تا تاریخ {$endJ} معتبر خواهد بود.\nتمدید قرارداد با توافق کتبی طرفین امکان‌پذیر است.",
                'highlight' => true,
            ],
            [
                'title' => 'ماده ۶ ـ مبلغ قرارداد و نحوه پرداخت',
                'highlight' => true,
                'body' => "۱. حق‌الزحمه خدمات موضوع قرارداد مبلغ {$monthlyLabel} به‌صورت ماهانه تعیین می‌گردد.\n۲. پرداخت حق‌الزحمه به‌صورت ماهانه و در تاریخ {$paymentDay} هر ماه انجام می‌شود.\n۳. هزینه ماه‌های ناقص در ابتدا یا انتهای قرارداد، متناسب با تعداد روزهای ارائه خدمات محاسبه می‌شود.\n۴. پرداخت از طریق اطلاعات بانکی زیر یا درگاه بانکی موجود در نرم‌افزار انجام می‌شود:\nنام مجموعه: ".self::PROVIDER_BANK_NAME."\nشماره کارت: ".self::PROVIDER_CARD."\n۵. هزینه خدمات خارج از موضوع قرارداد با توافق جداگانه محاسبه خواهد شد.\n\nجزئیات مبلغ ماهانه:\n• بیس هزینه: ".self::formatRial((int) $offer->base_fee_rial).$addonLines."\n• جمع ماهانه: {$monthlyLabel}",
            ],
            [
                'title' => 'ماده ۷ ـ تعهدات مجری',
                'body' => "۱. انجام خدمات با دقت، نظم و رعایت اصول حرفه‌ای حسابداری.\n۲. حفظ محرمانگی اطلاعات مالی و تجاری کارفرما.\n۳. ارائه گزارش‌های مالی در بازه‌های توافق‌شده.\n۴. اطلاع‌رسانی درباره مغایرت‌ها و مشکلات مشاهده‌شده در اسناد مالی.\n۵. خودداری از افشای اطلاعات مشتریان، فروشندگان و اطلاعات تجاری کارفرما.\n۶. استفاده از اطلاعات و دسترسی‌های کارفرما صرفاً در راستای اجرای موضوع قرارداد.\n۷. خودداری از انجام پرداخت یا انتقال وجه از حساب‌های کارفرما بدون مجوز صریح وی.",
            ],
            [
                'title' => 'ماده ۸ ـ تعهدات کارفرما',
                'body' => "۱. ارائه کلیه اسناد، فاکتورها و مدارک مالی مورد نیاز به مجری.\n۲. اعلام صحیح و کامل اطلاعات مربوط به فروش، خرید، هزینه‌ها و دریافت‌ها.\n۳. همکاری لازم جهت دسترسی مجری به اطلاعات نرم‌افزار وبینو.\n۴. اعلام کلیه حساب‌های بانکی، چک‌ها و تعهدات مالی مرتبط با فعالیت فروشگاه.\n۵. پرداخت حق‌الزحمه در موعد مقرر.\n۶. تأیید و پاسخ‌گویی به موارد مالی نیازمند تصمیم‌گیری یا مجوز.\n۷. مسئولیت صحت اسناد و اطلاعات اولیه ارائه‌شده بر عهده کارفرما خواهد بود.",
            ],
            [
                'title' => 'ماده ۹ ـ محرمانگی و حفظ اطلاعات',
                'body' => "مجری متعهد است کلیه اطلاعات مالی، اسناد حسابداری، اطلاعات مشتریان، تأمین‌کنندگان و سایر اطلاعات تجاری کارفرما را محرمانه تلقی نماید.\nانتقال یا افشای اطلاعات به اشخاص ثالث بدون رضایت کارفرما ممنوع است؛ مگر در موارد الزام قانونی.\nاین تعهد پس از پایان قرارداد نیز معتبر خواهد بود.",
            ],
            [
                'title' => 'ماده ۱۰ ـ فسخ قرارداد',
                'body' => "۱. هر یک از طرفین می‌توانند با اعلام کتبی حداقل ۳۰ روز قبل، درخواست خاتمه قرارداد را ارائه نمایند.\n۲. در صورت نقض تعهدات اساسی هر یک از طرفین و عدم رفع آن پس از اخطار کتبی و مهلت متعارف، طرف مقابل حق فسخ قرارداد را خواهد داشت.\n۳. در زمان خاتمه قرارداد، طرفین موظف به تسویه مطالبات و تعهدات مالی مربوط به دوره همکاری هستند.\n۴. مجری موظف است پس از تسویه حساب، گزارش‌ها و اسناد مربوط به خدمات انجام‌شده را به کارفرما تحویل دهد.",
            ],
            [
                'title' => 'ماده ۱۱ ـ حل اختلاف',
                'body' => 'در صورت بروز اختلاف، طرفین ابتدا از طریق مذاکره و توافق برای حل موضوع اقدام خواهند کرد. در صورت عدم حصول توافق، رسیدگی از طریق مراجع قانونی صالح انجام خواهد شد.',
            ],
            [
                'title' => 'ماده ۱۲ ـ نسخ قرارداد',
                'body' => "این قرارداد در ۱۲ ماده و دو نسخه متحدالمتن تنظیم شده و هر نسخه دارای اعتبار یکسان است.\nامضای طرفین (از جمله تأیید با کد پیامکی دوعاملی در نرم‌افزار وبینو) به منزله مطالعه، پذیرش و تعهد به اجرای مفاد قرارداد خواهد بود.",
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatOffer(AccountingServiceOffer $offer, ?User $viewer = null): array
    {
        $offer->loadMissing('items', 'atelier', 'contract');
        $monthly = $this->monthlyTotalForOffer($offer);
        $canSign = $offer->status === AccountingServiceOffer::STATUS_CONFIGURED;
        $clauses = ($canSign || $offer->status === AccountingServiceOffer::STATUS_SIGNED)
            ? $this->buildClauses($offer, $monthly)
            : [];

        return [
            'id' => $offer->id,
            'atelier_id' => $offer->atelier_id,
            'shop_name' => $offer->atelier->name ?? null,
            'status' => $offer->status,
            'status_label' => AccountingServiceOffer::STATUSES[$offer->status] ?? $offer->status,
            'base_fee_rial' => $offer->base_fee_rial !== null ? (int) $offer->base_fee_rial : null,
            'base_fee_toman' => $offer->base_fee_rial !== null ? (int) floor(((int) $offer->base_fee_rial) / 10) : null,
            'monthly_fee_rial' => $monthly,
            'monthly_fee_toman' => (int) floor($monthly / 10),
            'service_starts_on' => optional($offer->service_starts_on)->format('Y-m-d'),
            'service_starts_on_jalali' => self::toJalaliDate($offer->service_starts_on),
            'service_ends_on' => optional($offer->service_ends_on)->format('Y-m-d'),
            'service_ends_on_jalali' => self::toJalaliDate($offer->service_ends_on),
            'payment_day' => (int) $offer->payment_day,
            'contract_number' => $offer->contract_number,
            'employer_name' => $offer->employer_name,
            'employer_national_id' => $offer->employer_national_id,
            'employer_address' => $offer->employer_address,
            'employer_phone' => $offer->employer_phone,
            'admin_note' => $offer->admin_note,
            'requested_at' => optional($offer->requested_at)->toIso8601String(),
            'configured_at' => optional($offer->configured_at)->toIso8601String(),
            'items' => $offer->items->map(fn (AccountingServiceOfferItem $i) => [
                'id' => $i->id,
                'addon_id' => $i->addon_id,
                'title' => $i->title,
                'price_rial' => (int) $i->price_rial,
                'price_toman' => (int) floor(((int) $i->price_rial) / 10),
                'sort_order' => (int) $i->sort_order,
            ])->values()->all(),
            'clauses' => $clauses,
            'provider' => [
                'name' => self::PROVIDER_NAME,
                'address' => self::PROVIDER_ADDRESS,
                'phone' => self::PROVIDER_PHONE,
                'bank_name' => self::PROVIDER_BANK_NAME,
                'card' => self::PROVIDER_CARD,
            ],
            'contract_id' => $offer->contract->id ?? null,
            'signed_at' => optional($offer->contract->signed_at ?? null)->toIso8601String(),
            'can_sign' => $canSign && $viewer && ShopStaffAccess::isOwner($viewer),
            'contract_version' => self::VERSION,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatInvoice(AccountingServiceInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'contract_id' => $invoice->contract_id,
            'period_key' => $invoice->period_key,
            'period_label' => $invoice->period_label,
            'amount_rial' => (int) $invoice->amount_rial,
            'amount_toman' => (int) floor(((int) $invoice->amount_rial) / 10),
            'due_on' => optional($invoice->due_on)->format('Y-m-d'),
            'due_on_jalali' => self::toJalaliDate($invoice->due_on),
            'status' => $invoice->status,
            'payable' => $invoice->isPayable(),
            'paid_at' => optional($invoice->paid_at)->toIso8601String(),
            'gateway_payment_id' => $invoice->gateway_payment_id,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function formatAddons($addons): array
    {
        return collect($addons)->map(fn (AccountingServiceAddon $a) => [
            'id' => $a->id,
            'title' => $a->title,
            'price_rial' => (int) $a->price_rial,
            'price_toman' => (int) floor(((int) $a->price_rial) / 10),
            'is_active' => (bool) $a->is_active,
            'sort_order' => (int) $a->sort_order,
        ])->values()->all();
    }
}
