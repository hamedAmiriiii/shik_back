<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\GoogleSheets\ShopGoogleOAuth;
use App\Services\OnlineStorefrontSettings;
use App\Services\ReservMenuTheme;
use App\Services\ShopLoyaltyCreditTierService;
use App\Tools\ImageTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class SettingController extends Controller
{
    /** فقط ادمین سامانه می‌تواند شارژ پیامک یا دسترسی خدمات را عوض کند */
    private const ADMIN_ONLY_KEYS = [
        'shop_sms_quota',
        'room_services_enabled',
        'restaurant_cafe_enabled',
        'produced_goods_enabled',
        'accounting_enabled',
        'customer_club_enabled',
        'smart_customer_club_enabled',
    ];

    /**
     * دریافت همه تنظیمات
     */
    public function index(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $q = Setting::query();
        $aid = $this->staffShopAtelierId($request);
        if ($aid !== null) {
            $q->where('atelier_id', $aid);
        } else {
            $q->whereNull('atelier_id');
        }
        $settings = $q->whereNotIn('key', ShopGoogleOAuth::PRIVATE_SETTING_KEYS)->get()->pluck('value', 'key');

        return response($settings, 200);
    }

    /**
     * دریافت یک setting خاص
     */
    public function show(Request $request, $key)
    {
        if ($key === 'loyalty-credit-tiers') {
            return $this->getLoyaltyCreditTiers($request);
        }
        if (in_array($key, ShopGoogleOAuth::PRIVATE_SETTING_KEYS, true)) {
            return response()->json(['message' => 'این تنظیم قابل خواندن نیست.'], 403);
        }

        $this->bindShopSettingAtelierFromRequest($request);
        $value = Setting::get($key);
        return response(['key' => $key, 'value' => $value], 200);
    }

    /**
     * به‌روزرسانی یک setting
     */
    public function update(Request $request, $key)
    {
        if ($key === 'loyalty-credit-tiers') {
            return $this->setLoyaltyCreditTiers($request);
        }

        if (in_array($key, self::ADMIN_ONLY_KEYS, true)) {
            return response()->json([
                'message' => 'این تنظیم فقط توسط ادمین سامانه قابل تغییر است.',
            ], 403);
        }
        if (in_array($key, ShopGoogleOAuth::PRIVATE_SETTING_KEYS, true)
            || in_array($key, ReservMenuTheme::MANAGED_KEYS, true)
            || in_array($key, OnlineStorefrontSettings::MANAGED_KEYS, true)
            || $key === OnlineStorefrontSettings::KEY) {
            return response()->json(['message' => 'این تنظیم از این مسیر قابل تغییر نیست.'], 403);
        }

        $this->bindShopSettingAtelierFromRequest($request);
        $this->mergeRequestPayload($request, ['value']);
        $request->validate([
            'value' => 'nullable',
        ]);

        $value = $this->normalizeSettingValue($request->input('value'));
        if ($key === ReservMenuTheme::THEME_KEY) {
            $value = ReservMenuTheme::normalize((string) $value);
        }
        if ($key === \App\Services\SaleDiscountService::SETTING_KEY) {
            $validated = \App\Services\SaleDiscountService::validatedSettingValue($value);
            if ($validated === null) {
                return response()->json([
                    'message' => 'سقف درصد تخفیف باید عددی بین ۰ تا ۱۰۰ باشد.',
                ], 422);
            }
            $value = $validated;
        }

        Setting::set($key, $value);
        
        return response([
            'message' => 'تنظیمات با موفقیت به‌روزرسانی شد',
            'key' => $key,
            'value' => $value
        ], 200);
    }

    /**
     * تم منوی سفارش میز + پس‌زمینهٔ آپلودشده.
     */
    public function getReservMenuTheme(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);

        return response([
            'themes' => ReservMenuTheme::THEMES,
            'menu_theme' => ReservMenuTheme::forApi(),
        ], 200);
    }

    /**
     * آپلود ویدیو/تصویر متحرک پس‌زمینهٔ منوی میز (فیلد file).
     */
    public function uploadReservMenuBackground(Request $request)
    {
        if ($this->staffShopAtelierId($request) === null) {
            return response()->json(['message' => 'این تنظیم فقط برای حساب متصل به فروشگاه است.'], 422);
        }
        $this->bindShopSettingAtelierFromRequest($request);

        $maxKb = (int) (ReservMenuTheme::BG_MAX_BYTES / 1024);
        $request->validate([
            'file' => "required|file|max:{$maxKb}|mimes:mp4,webm,mov,gif,webp,jpeg,jpg,png",
        ], [
            'file.max' => 'حجم فایل نباید بیشتر از ۱۵ مگابایت باشد.',
            'file.mimes' => 'فقط ویدیو (mp4، webm، mov) یا تصویر (gif، webp، jpg، png) مجاز است.',
        ]);

        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $extName = strtolower((string) $file->getClientOriginalExtension());
        $isVideo = str_starts_with($mime, 'video/') || in_array($extName, ['mp4', 'webm', 'mov'], true);
        if ($extName === 'webm') {
            $ext = 'webm';
        } elseif ($extName === 'mov') {
            $ext = 'mov';
        } elseif ($isVideo) {
            $ext = 'mp4';
        } elseif ($extName === 'gif' || $mime === 'image/gif') {
            $ext = 'gif';
        } elseif ($extName === 'webp' || $mime === 'image/webp') {
            $ext = 'webp';
        } elseif ($extName === 'png' || $mime === 'image/png') {
            $ext = 'png';
        } else {
            $ext = 'jpg';
        }

        $atelierId = Setting::contextAtelierId();
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || $contents === '') {
            return response()->json(['message' => 'خواندن فایل ناموفق بود.'], 422);
        }
        $oldPath = trim((string) Setting::get(ReservMenuTheme::BG_MEDIA_KEY, ''));
        $path = ImageTools::saveFile(
            "/reserv-menu/{$atelierId}/background_".time().".{$ext}",
            $contents
        );

        Setting::set(ReservMenuTheme::BG_MEDIA_KEY, $path);
        Setting::set(ReservMenuTheme::BG_MEDIA_TYPE_KEY, $isVideo ? 'video' : 'image');
        $this->deletePublicFile($oldPath);

        return response([
            'message' => 'پس‌زمینهٔ منو ذخیره شد',
            'menu_theme' => ReservMenuTheme::forApi(),
        ], 200);
    }

    public function deleteReservMenuBackground(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);

        $this->deletePublicFile(trim((string) Setting::get(ReservMenuTheme::BG_MEDIA_KEY, '')));
        Setting::set(ReservMenuTheme::BG_MEDIA_KEY, '');
        Setting::set(ReservMenuTheme::BG_MEDIA_TYPE_KEY, '');

        return response([
            'message' => 'پس‌زمینهٔ منو حذف شد',
            'menu_theme' => ReservMenuTheme::forApi(),
        ], 200);
    }

    /**
     * آپلود آیکون فروشگاه برای هدر منوی میز (فیلد file).
     */
    public function uploadReservMenuIcon(Request $request)
    {
        if ($this->staffShopAtelierId($request) === null) {
            return response()->json(['message' => 'این تنظیم فقط برای حساب متصل به فروشگاه است.'], 422);
        }
        $this->bindShopSettingAtelierFromRequest($request);

        $maxKb = (int) (ReservMenuTheme::ICON_MAX_BYTES / 1024);
        $request->validate([
            'file' => "required|file|max:{$maxKb}|mimes:jpeg,jpg,png,webp,gif",
        ], [
            'file.max' => 'حجم آیکون نباید بیشتر از ۲ مگابایت باشد.',
            'file.mimes' => 'فقط تصویر (jpg، png، webp، gif) مجاز است.',
        ]);

        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $extName = strtolower((string) $file->getClientOriginalExtension());
        if ($extName === 'webp' || $mime === 'image/webp') {
            $ext = 'webp';
        } elseif ($extName === 'png' || $mime === 'image/png') {
            $ext = 'png';
        } elseif ($extName === 'gif' || $mime === 'image/gif') {
            $ext = 'gif';
        } else {
            $ext = 'jpg';
        }

        $atelierId = Setting::contextAtelierId();
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || $contents === '') {
            return response()->json(['message' => 'خواندن فایل ناموفق بود.'], 422);
        }
        $oldPath = trim((string) Setting::get(ReservMenuTheme::ICON_MEDIA_KEY, ''));
        $path = ImageTools::saveFile(
            "/reserv-menu/{$atelierId}/icon_".time().".{$ext}",
            $contents
        );

        Setting::set(ReservMenuTheme::ICON_MEDIA_KEY, $path);
        $this->deletePublicFile($oldPath);

        return response([
            'message' => 'آیکون فروشگاه ذخیره شد',
            'menu_theme' => ReservMenuTheme::forApi(),
        ], 200);
    }

    public function deleteReservMenuIcon(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);

        $this->deletePublicFile(trim((string) Setting::get(ReservMenuTheme::ICON_MEDIA_KEY, '')));
        Setting::set(ReservMenuTheme::ICON_MEDIA_KEY, '');

        return response([
            'message' => 'آیکون فروشگاه حذف شد',
            'menu_theme' => ReservMenuTheme::forApi(),
        ], 200);
    }

    /**
     * تنظیمات ظاهر ویترین فروشگاه آنلاین — فقط با دسترسی فعال فروشگاه.
     */
    private function ensureOnlineStorefrontAccess(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json(['message' => 'این تنظیم فقط برای حساب متصل به فروشگاه است.'], 422);
        }
        $atelier = \App\Models\Atelier::find($atelierId);
        if (! $atelier || ! $atelier->isShopAccessActive()) {
            return response()->json([
                'message' => 'دسترسی فروشگاه آنلاین فعال نیست.',
                'shop_access_active' => false,
            ], 403);
        }

        return null;
    }

    public function getOnlineStorefront(Request $request)
    {
        if ($denied = $this->ensureOnlineStorefrontAccess($request)) {
            return $denied;
        }
        $this->bindShopSettingAtelierFromRequest($request);

        return response([
            'storefront' => OnlineStorefrontSettings::forApi(),
            'blocks' => OnlineStorefrontSettings::BLOCKS,
        ], 200);
    }

    public function updateOnlineStorefront(Request $request)
    {
        if ($denied = $this->ensureOnlineStorefrontAccess($request)) {
            return $denied;
        }
        $this->bindShopSettingAtelierFromRequest($request);
        $this->mergeRequestPayload($request, [
            'logo_url',
            'primary_color',
            'banners',
            'block_order',
            'hidden_category_ids',
            'show_header_categories',
            'show_category_row',
            'product_card_style',
            'trust_items',
        ]);

        $payload = $request->only([
            'logo_url',
            'primary_color',
            'banners',
            'block_order',
            'hidden_category_ids',
            'show_header_categories',
            'show_category_row',
            'product_card_style',
            'trust_items',
        ]);

        $storefront = OnlineStorefrontSettings::save($payload);

        return response([
            'message' => 'تنظیمات ویترین ذخیره شد',
            'storefront' => $storefront,
        ], 200);
    }

    public function uploadOnlineStorefrontLogo(Request $request)
    {
        if ($denied = $this->ensureOnlineStorefrontAccess($request)) {
            return $denied;
        }
        $this->bindShopSettingAtelierFromRequest($request);

        $maxKb = (int) (OnlineStorefrontSettings::LOGO_MAX_BYTES / 1024);
        $request->validate([
            'file' => "required|file|max:{$maxKb}|mimes:jpeg,jpg,png,webp,gif",
        ], [
            'file.max' => 'حجم لوگو نباید بیشتر از ۲ مگابایت باشد.',
            'file.mimes' => 'فقط تصویر (jpg، png، webp، gif) مجاز است.',
        ]);

        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $extName = strtolower((string) $file->getClientOriginalExtension());
        if ($extName === 'webp' || $mime === 'image/webp') {
            $ext = 'webp';
        } elseif ($extName === 'png' || $mime === 'image/png') {
            $ext = 'png';
        } elseif ($extName === 'gif' || $mime === 'image/gif') {
            $ext = 'gif';
        } else {
            $ext = 'jpg';
        }

        $atelierId = Setting::contextAtelierId();
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || $contents === '') {
            return response()->json(['message' => 'خواندن فایل ناموفق بود.'], 422);
        }
        $oldPath = trim((string) Setting::get(OnlineStorefrontSettings::LOGO_MEDIA_KEY, ''));
        $path = ImageTools::saveFile(
            "/online-storefront/{$atelierId}/logo_".time().".{$ext}",
            $contents
        );

        Setting::set(OnlineStorefrontSettings::LOGO_MEDIA_KEY, $path);
        $this->deletePublicFile($oldPath);

        return response([
            'message' => 'لوگوی فروشگاه ذخیره شد',
            'storefront' => OnlineStorefrontSettings::forApi(),
        ], 200);
    }

    public function deleteOnlineStorefrontLogo(Request $request)
    {
        if ($denied = $this->ensureOnlineStorefrontAccess($request)) {
            return $denied;
        }
        $this->bindShopSettingAtelierFromRequest($request);

        $this->deletePublicFile(trim((string) Setting::get(OnlineStorefrontSettings::LOGO_MEDIA_KEY, '')));
        Setting::set(OnlineStorefrontSettings::LOGO_MEDIA_KEY, '');

        return response([
            'message' => 'لوگوی فروشگاه حذف شد',
            'storefront' => OnlineStorefrontSettings::forApi(),
        ], 200);
    }

    public function uploadOnlineStorefrontBanner(Request $request)
    {
        if ($denied = $this->ensureOnlineStorefrontAccess($request)) {
            return $denied;
        }
        $this->bindShopSettingAtelierFromRequest($request);

        $maxKb = (int) (OnlineStorefrontSettings::BANNER_MAX_BYTES / 1024);
        $request->validate([
            'file' => "required|file|max:{$maxKb}|mimes:jpeg,jpg,png,webp,gif",
        ], [
            'file.max' => 'حجم بنر نباید بیشتر از ۴ مگابایت باشد.',
            'file.mimes' => 'فقط تصویر (jpg، png، webp، gif) مجاز است.',
        ]);

        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $extName = strtolower((string) $file->getClientOriginalExtension());
        if ($extName === 'webp' || $mime === 'image/webp') {
            $ext = 'webp';
        } elseif ($extName === 'png' || $mime === 'image/png') {
            $ext = 'png';
        } elseif ($extName === 'gif' || $mime === 'image/gif') {
            $ext = 'gif';
        } else {
            $ext = 'jpg';
        }

        $atelierId = Setting::contextAtelierId();
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || $contents === '') {
            return response()->json(['message' => 'خواندن فایل ناموفق بود.'], 422);
        }
        $path = ImageTools::saveFile(
            "/online-storefront/{$atelierId}/banner_".time().".{$ext}",
            $contents
        );

        return response([
            'message' => 'بنر آپلود شد',
            'image_url' => Storage::url($path),
            'path' => $path,
        ], 200);
    }

    private function deletePublicFile(string $path): void
    {
        if ($path !== '' && Storage::exists('public/'.$path)) {
            Storage::delete('public/'.$path);
        }
    }

    /**
     * دریافت وضعیت فعال بودن اعتبار
     */
    public function getLoyaltyCreditStatus(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $isEnabled = Setting::isEnabled('enable_loyalty_credit', true);
        return response([
            'enable_loyalty_credit' => $isEnabled,
            'value' => $isEnabled ? '1' : '0'
        ], 200);
    }

    /**
     * تغییر وضعیت فعال بودن اعتبار
     */
    public function toggleLoyaltyCredit(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $request->validate([
            'enabled' => 'required|boolean',
        ]);

        $value = $request->input('enabled') ? '1' : '0';
        Setting::set('enable_loyalty_credit', $value);
        
        return response([
            'message' => 'وضعیت اعتبار با موفقیت تغییر کرد',
            'enable_loyalty_credit' => $request->input('enabled'),
            'value' => $value
        ], 200);
    }

    /**
     * دریافت تعداد روز انقضای اعتبار
     */
    public function getCreditExpiryDays(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $days = (int) Setting::get('credit_expiry_days', 60);
        return response([
            'key' => 'credit_expiry_days',
            'value' => (string) $days,
            'days' => $days
        ], 200);
    }

    /**
     * تنظیم تعداد روز انقضای اعتبار
     */
    public function setCreditExpiryDays(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $request->validate([
            'days' => 'required|integer|min:1|max:365',
        ]);

        $days = $request->input('days');
        Setting::set('credit_expiry_days', (string) $days);
        
        return response([
            'message' => 'تعداد روز انقضای اعتبار با موفقیت تنظیم شد',
            'key' => 'credit_expiry_days',
            'value' => (string) $days,
            'days' => $days
        ], 200);
    }

    /**
     * مهلت بازگشت کالای فروش‌رفته. days خالی = بدون محدودیت.
     */
    public function getSaleReturnDays(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $raw = Setting::get('sale_return_days', '');
        $days = ($raw === null || trim((string) $raw) === '' || ! is_numeric($raw)) ? null : (int) $raw;

        return response([
            'key' => 'sale_return_days',
            'value' => $days === null ? '' : (string) $days,
            'days' => $days,
        ], 200);
    }

    public function setSaleReturnDays(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $request->validate([
            'days' => 'nullable|integer|min:0|max:3650',
        ]);

        $days = $request->input('days');
        if ($days === null || $days === '') {
            Setting::set('sale_return_days', '');
            $stored = null;
        } else {
            $stored = (int) $days;
            Setting::set('sale_return_days', (string) $stored);
        }

        return response([
            'message' => $stored === null
                ? 'محدودیت بازگشت کالا برداشته شد'
                : 'مهلت بازگشت کالا ذخیره شد',
            'key' => 'sale_return_days',
            'value' => $stored === null ? '' : (string) $stored,
            'days' => $stored,
        ], 200);
    }

    /**
     * ایجاد یا به‌روزرسانی یک setting (POST)
     */
    public function store(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $this->mergeRequestPayload($request, ['key', 'value']);
        $request->validate([
            'key' => 'required|string|max:255',
            'value' => 'nullable',
        ]);

        if (in_array($request->input('key'), self::ADMIN_ONLY_KEYS, true)) {
            return response()->json([
                'message' => 'اعتبار پیامک فقط توسط ادمین قابل شارژ است.',
            ], 403);
        }
        if (in_array($request->input('key'), ReservMenuTheme::MANAGED_KEYS, true)) {
            return response()->json(['message' => 'این تنظیم از این مسیر قابل تغییر نیست.'], 403);
        }

        $value = $this->normalizeSettingValue($request->input('value'));
        if ($request->input('key') === ReservMenuTheme::THEME_KEY) {
            $value = ReservMenuTheme::normalize($value);
        }
        if ($request->input('key') === \App\Services\SaleDiscountService::SETTING_KEY) {
            $validated = \App\Services\SaleDiscountService::validatedSettingValue($value);
            if ($validated === null) {
                return response()->json([
                    'message' => 'سقف درصد تخفیف باید عددی بین ۰ تا ۱۰۰ باشد.',
                ], 422);
            }
            $value = $validated;
        }

        Setting::set($request->input('key'), $value);
        
        return response([
            'message' => 'تنظیمات با موفقیت ایجاد/به‌روزرسانی شد',
            'key' => $request->input('key'),
            'value' => $value
        ], 201);
    }

    /**
     * بازه‌های درصد اعتبار وفاداری فروشگاه (حداکثر ۵ بازه).
     */
    public function getLoyaltyCreditTiers(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $atelierId = $this->staffShopAtelierId($request);

        return response([
            'max_tiers' => \App\Models\ShopLoyaltyCreditTier::MAX_TIERS_PER_SHOP,
            'tiers' => ShopLoyaltyCreditTierService::tiersForApi($atelierId),
        ], 200);
    }

    /**
     * ثبت بازه‌های درصد اعتبار وفاداری فروشگاه.
     *
     * tiers: [{ max_amount: 1000000, percent: 3 }, { max_amount: 2000000, percent: 4 }, { max_amount: null, percent: 5 }]
     */
    public function setLoyaltyCreditTiers(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $atelierId = $this->staffShopAtelierId($request);
        if ($atelierId === null) {
            return response()->json([
                'message' => 'تنظیم بازه‌های اعتبار فقط برای حساب پرسنل متصل به فروشگاه امکان‌پذیر است.',
            ], 422);
        }

        $request->validate([
            'tiers' => 'required|array|min:1|max:'.\App\Models\ShopLoyaltyCreditTier::MAX_TIERS_PER_SHOP,
            'tiers.*.max_amount' => 'nullable|numeric|min:1',
            'tiers.*.percent' => 'nullable|numeric|min:0|max:100',
            'tiers.*.value' => 'nullable|numeric|min:0|max:100',
        ]);

        $tiers = $this->normalizeLoyaltyCreditTiersInput($request->input('tiers', []));

        try {
            ShopLoyaltyCreditTierService::syncTiers($atelierId, $tiers);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'بازه‌های اعتبار با موفقیت ثبت شد.',
            'max_tiers' => \App\Models\ShopLoyaltyCreditTier::MAX_TIERS_PER_SHOP,
            'tiers' => ShopLoyaltyCreditTierService::tiersForApi($atelierId),
        ], 200);
    }

    /**
     * دریافت نرخ سود ماهانه اقساط
     */
    public function getInstallmentInterestRate(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $rate = (float) Setting::get('installment_monthly_interest_rate', 0);
        return response([
            'key' => 'installment_monthly_interest_rate',
            'value' => (string) $rate,
            'rate' => $rate,
            'rate_percent' => $rate . '%'
        ], 200);
    }

    /**
     * تنظیم نرخ سود ماهانه اقساط
     */
    public function setInstallmentInterestRate(Request $request)
    {
        $this->bindShopSettingAtelierFromRequest($request);
        $request->validate([
            'rate' => 'required|numeric|min:0|max:100',
        ]);

        $rate = $request->input('rate');
        Setting::set('installment_monthly_interest_rate', (string) $rate);
        
        return response([
            'message' => 'نرخ سود ماهانه با موفقیت تنظیم شد',
            'key' => 'installment_monthly_interest_rate',
            'value' => (string) $rate,
            'rate' => $rate,
            'rate_percent' => $rate . '%'
        ], 200);
    }

    /**
     * دریافت تنظیمات حقوق کارمندان فروشگاه.
     */
    public function getPayrollSettings(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        Setting::setContextAtelierId($atelierId);

        $hourlyWage = (float) Setting::get('salary_hourly_wage', '0');
        $monthlyWorkHours = (float) Setting::get('salary_monthly_work_hours', '220');

        return response([
            'salary_hourly_wage' => $hourlyWage,
            'salary_monthly_work_hours' => $monthlyWorkHours,
            'payroll_tax_percent' => (float) Setting::get('payroll_tax_percent', '0'),
            'payroll_insurance_employee_percent' => (float) Setting::get('payroll_insurance_employee_percent', '0'),
            'payroll_insurance_employer_percent' => (float) Setting::get('payroll_insurance_employer_percent', '0'),
            'payroll_tax_fixed' => (float) Setting::get('payroll_tax_fixed', '0'),
            'payroll_insurance_fixed' => (float) Setting::get('payroll_insurance_fixed', '0'),
        ], 200);
    }

    /**
     * تنظیم حقوق پایه ساعتی و ساعات کار ماهانه.
     */
    public function setPayrollSettings(Request $request)
    {
        $atelierId = $this->staffShopAtelierId($request);
        Setting::setContextAtelierId($atelierId);

        $this->mergeRequestPayload($request, [
            'salary_hourly_wage',
            'salary_monthly_work_hours',
            'hourly_wage',
            'monthly_work_hours',
            'payroll_tax_percent',
            'payroll_insurance_employee_percent',
            'payroll_insurance_employer_percent',
            'payroll_tax_fixed',
            'payroll_insurance_fixed',
        ]);

        if (! $request->has('salary_hourly_wage') && $request->has('hourly_wage')) {
            $request->merge(['salary_hourly_wage' => $request->input('hourly_wage')]);
        }
        if (! $request->has('salary_monthly_work_hours') && $request->has('monthly_work_hours')) {
            $request->merge(['salary_monthly_work_hours' => $request->input('monthly_work_hours')]);
        }

        $request->validate([
            'salary_hourly_wage' => 'required|numeric|min:0',
            'salary_monthly_work_hours' => 'required|numeric|min:1|max:744',
            'payroll_tax_percent' => 'nullable|numeric|min:0|max:100',
            'payroll_insurance_employee_percent' => 'nullable|numeric|min:0|max:100',
            'payroll_insurance_employer_percent' => 'nullable|numeric|min:0|max:100',
            'payroll_tax_fixed' => 'nullable|numeric|min:0',
            'payroll_insurance_fixed' => 'nullable|numeric|min:0',
        ]);

        $hourlyWage = (float) $request->input('salary_hourly_wage');
        $monthlyWorkHours = (float) $request->input('salary_monthly_work_hours');
        $taxPercent = (float) $request->input('payroll_tax_percent', 0);
        $insEmp = (float) $request->input('payroll_insurance_employee_percent', 0);
        $insEmpoyer = (float) $request->input('payroll_insurance_employer_percent', 0);
        $taxFixed = (float) $request->input('payroll_tax_fixed', 0);
        $insFixed = (float) $request->input('payroll_insurance_fixed', 0);

        Setting::set('salary_hourly_wage', (string) $hourlyWage);
        Setting::set('salary_monthly_work_hours', (string) $monthlyWorkHours);
        Setting::set('payroll_tax_percent', (string) $taxPercent);
        Setting::set('payroll_insurance_employee_percent', (string) $insEmp);
        Setting::set('payroll_insurance_employer_percent', (string) $insEmpoyer);
        Setting::set('payroll_tax_fixed', (string) $taxFixed);
        Setting::set('payroll_insurance_fixed', (string) $insFixed);

        return response([
            'message' => 'تنظیمات حقوق با موفقیت ذخیره شد.',
            'salary_hourly_wage' => $hourlyWage,
            'salary_monthly_work_hours' => $monthlyWorkHours,
            'payroll_tax_percent' => $taxPercent,
            'payroll_insurance_employee_percent' => $insEmp,
            'payroll_insurance_employer_percent' => $insEmpoyer,
            'payroll_tax_fixed' => $taxFixed,
            'payroll_insurance_fixed' => $insFixed,
        ], 200);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tiers
     * @return array<int, array{max_amount: mixed, percent: float|int|string}>
     */
    protected function normalizeLoyaltyCreditTiersInput(array $tiers): array
    {
        $normalized = [];

        foreach ($tiers as $index => $tier) {
            $percent = $tier['percent'] ?? $tier['value'] ?? null;
            if ($percent === null || $percent === '') {
                throw new InvalidArgumentException('درصد بازه '.($index + 1).' الزامی است.');
            }

            $normalized[] = [
                'max_amount' => $tier['max_amount'] ?? null,
                'percent' => $percent,
            ];
        }

        return $normalized;
    }

    /**
     * مقدار تنظیم می‌تواند خالی باشد (مثلاً مرچنت زرین‌پال یا شماره کارت).
     */
    private function normalizeSettingValue($value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }
}

