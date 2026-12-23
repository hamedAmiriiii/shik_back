<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Atelier;
use App\Models\User;
use App\Services\Marketing\MarketingService;
use App\Services\ShopReferralService;
use App\Tools\ImageTools;
use App\Tools\SmsTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /** تصویر JPEG خیلی کوچک (۱×۱) برای پر کردن فیلدهای تصویر اختیاری در ثبت مرحلهٔ اول فروشگاه */
    private const PLACEHOLDER_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDAREAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAP/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwABmX/9k=';

    private const SHOP_REGISTRATION_OTP_PREFIX = 'shop_registration_otp:';

    private const SHOP_REGISTRATION_OTP_COOLDOWN_PREFIX = 'shop_registration_otp_sent_at:';

    /** اعتبار کد تأیید تلفن (ثبت فروشگاه) به دقیقه */
    private const SHOP_REGISTRATION_OTP_TTL_MINUTES = 10;

    /** حداقل فاصله بین دو درخواست ارسال کد برای یک شماره (ثانیه) */
    private const SHOP_REGISTRATION_OTP_RESEND_SECONDS = 90;

    private const FORGOT_PASSWORD_OTP_PREFIX = 'forgot_password_otp:';

    private const FORGOT_PASSWORD_OTP_COOLDOWN_PREFIX = 'forgot_password_otp_sent_at:';

    private const FORGOT_PASSWORD_OTP_TTL_MINUTES = 10;

    private const FORGOT_PASSWORD_OTP_RESEND_SECONDS = 90;

    /**
     * درخواست کد تأیید پیامکی قبل از ثبت‌نام نقش «فروشگاه».
     */
    public function sendRegistrationPhoneCode(Request $request)
    {
        $data = $request->validate([
            'phone' => 'required|numeric|digits:11',
        ]);
        $phone = $data['phone'];

        $cooldownKey = self::SHOP_REGISTRATION_OTP_COOLDOWN_PREFIX.$phone;
        $lastSent = Cache::get($cooldownKey);
        if ($lastSent !== null && (time() - (int) $lastSent) < self::SHOP_REGISTRATION_OTP_RESEND_SECONDS) {
            $wait = self::SHOP_REGISTRATION_OTP_RESEND_SECONDS - (time() - (int) $lastSent);

            return response([
                'message' => 'لطفاً قبل از درخواست مجدد چند لحظه صبر کنید.',
                'retry_after_seconds' => max(1, $wait),
            ], 429);
        }

        $code = (string) mt_rand(10000, 99999);
        Cache::put(
            self::SHOP_REGISTRATION_OTP_PREFIX.$phone,
            $code,
            now()->addMinutes(self::SHOP_REGISTRATION_OTP_TTL_MINUTES)
        );
        Cache::put($cooldownKey, time(), now()->addMinutes(self::SHOP_REGISTRATION_OTP_TTL_MINUTES + 1));

        $text = 'کد تأیید ثبت‌نام فروشگاه: '.$code;
        $smsResult = SmsTools::sendSms($phone, $text);

        return response([
            'message' => 'کد تأیید به شمارهٔ شما ارسال شد.',
            'smsResult' => $smsResult,
        ], 201);
    }

    public function register(Request $request)
    {
        $types = array_map('intval', (array) $request->input('type', []));
        $includesShop = \App\Support\SenfAkasiAccess::isShopRegistration($request, $types);
        $includesSenf = \App\Support\SenfAkasiAccess::isSenfRegistration($request, $types);

        if ($includesShop) {
            $rules = [
                'name' => 'required|string',
                'last_name' => 'required|string',
                'type' => 'required|array|min:1',
                'type.*' => 'required|integer',
                'password' => 'required|string|max:255',
                'phone' => 'required|numeric|digits:11',
                'atelier_name' => 'required|string|max:255',
                'atelier_id' => 'nullable|numeric',
                'city_id' => 'nullable|numeric|exists:cities,id',
                'gender' => 'nullable|numeric|digits:1',
                'national_code' => 'nullable|string|digits:10|unique:users,national_code',
                'atelier_code' => 'nullable|string|max:50|unique:ateliers,code',
                'atelier_address' => 'nullable|string|max:255',
                'business_license' => 'nullable|string',
                'personality_image' => 'nullable|string',
                'birth_certificate' => 'nullable|string',
                'national_cart' => 'nullable|string',
                'tech_certificate' => 'nullable|string',
                'verification_code' => 'required|numeric|digits:5',
                'referral_code' => 'nullable|string|max:16',
            ];
            if (in_array(User::USER_TYPE_KEY['فیلم بردار'], $types, true)) {
                $rules['tech_certificate'] = 'required|string';
            }
            $fields = $request->validate($rules);

            $expected = Cache::get(self::SHOP_REGISTRATION_OTP_PREFIX.$fields['phone']);
            if ($expected === null || (string) $expected !== (string) $fields['verification_code']) {
                return response()->json([
                    'message' => $expected === null
                        ? 'کد تأیید منقضی شده است. دوباره درخواست کد بدهید.'
                        : 'کد تأیید اشتباه است.',
                ], 422);
            }
            Cache::forget(self::SHOP_REGISTRATION_OTP_PREFIX.$fields['phone']);
            Cache::forget(self::SHOP_REGISTRATION_OTP_COOLDOWN_PREFIX.$fields['phone']);
        } else {
            $fields = $request->validate([
                'name' => 'required|string',
                'last_name' => 'required|string',
                'atelier_id' => 'nullable|numeric',
                'city_id' => 'required|numeric|exists:cities,id',
                'type' => 'required|array|min:1',
                'type.*' => 'required|numeric|digits:1',
                'gender' => 'required|numeric|digits:1',
                'password' => 'required|string|max:255',
                'phone' => 'required|numeric|digits:11',
                'national_code' => 'required|string|digits:10',
                'personality_image' => 'required|string',
                'birth_certificate' => 'required|string',
                'tech_certificate' => 'required_if:type,' . User::USER_TYPE_KEY['فیلم بردار'] . '|string',
                'national_cart' => 'required|string',
                'atelier_name' => 'nullable|string|max:255',
                'atelier_code' => 'nullable|string|max:50',
                'atelier_address' => 'nullable|string|max:255',
                'business_license' => 'nullable|string',
            ]);
        }

        $photoTypes = array_intersect($types, \App\Support\SenfAkasiAccess::PHOTO_ROLE_IDS);
        if ($includesSenf && count($photoTypes) > 0) {
            $cityId = (int) ($fields['city_id'] ?? 0);
            if ($cityId <= 0 || ! \App\Support\SenfAkasiAccess::cityHasSenfAdmin($cityId)) {
                return response()->json([
                    'message' => 'برای این شهر ادمین تعیین نشده است. شهر دیگری را انتخاب کنید.',
                ], 422);
            }
        }

        $nationalCode = $fields['national_code']
            ?? $this->makeUniqueSyntheticNationalCode((string) $fields['phone']);

        $user = User::where('phone', $fields['phone'])->where('national_code', $nationalCode)->first();
        if (! $user) {
            $user = User::where('phone', $fields['phone'])->first();
            if ($user) {
                return response()->json([
                    'message' => 'این شمارهٔ موبایل قبلاً با حساب دیگری ثبت شده است.',
                ], 422);
            }
            $user = User::where('national_code', $nationalCode)->first();
            if ($user) {
                return response()->json([
                    'message' => 'این کد ملی قبلاً با حساب دیگری ثبت شده است.',
                ], 422);
            }

            $gender = $fields['gender'] ?? User::USER_GENDER_KEY['مرد'];

            $userPayload = [
                'name' => $fields['name'],
                'last_name' => $fields['last_name'],
                'atelier_id' => $fields['atelier_id'] ?? null,
                'city_id' => $fields['city_id'] ?? null,
                'gender' => $gender,
                'phone' => $fields['phone'],
                'national_code' => $nationalCode,
                'password' => bcrypt($fields['password']),
                'personality_image' => $this->saveImageField($request, 'personality_image', $nationalCode . '/personality_image.jpeg'),
                'birth_certificate' => $this->saveImageField($request, 'birth_certificate', $nationalCode . '/birth_certificate.jpeg'),
                'tech_certificate' => $this->saveImageField($request, 'tech_certificate', $nationalCode . '/tech_certificate.jpeg'),
                'national_cart' => $this->saveImageField($request, 'national_cart', $nationalCode . '/national_cart.jpeg'),
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'project_type')) {
                $userPayload['project_type'] = $includesSenf
                    ? \App\Support\ProjectType::SENF
                    : \App\Support\ProjectType::SHOP;
            }
            $user = User::create($userPayload);
        }

        $roles = array_map('intval', $user->roles()->select('id')->pluck('id')->toArray());
        $typeInts = array_map('intval', $fields['type']);
        $diffs = array_diff($typeInts, $roles);
        if (count($diffs)) {
            $user->roles()->attach($diffs);
            $user->save();
        }

        if ($includesShop) {
            $atelierCode = $fields['atelier_code'] ?? $this->generateUniqueAtelierCode($fields['atelier_name'], (string) $fields['phone']);
            $address = $fields['atelier_address'] ?? '—';
            $businessLicense = $this->saveImageField(
                $request,
                'business_license',
                $nationalCode . '/business_license.jpeg'
            );

            $atelierPayload = array_merge([
                'name' => $fields['atelier_name'],
                'code' => $atelierCode,
                'address' => $address,
                'business_license' => $businessLicense,
            ], Atelier::trialAccessAttributes());
            if (\Illuminate\Support\Facades\Schema::hasColumn('ateliers', 'project_type')) {
                $atelierPayload['project_type'] = \App\Support\ProjectType::SHOP;
            }
            $atelier = Atelier::create($atelierPayload);
            $userUpdates = [
                'atelier_id' => $atelier->id,
                'shop_staff_role' => 'owner',
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'project_type')) {
                $userUpdates['project_type'] = \App\Support\ProjectType::SHOP;
            }
            $user->update($userUpdates);

            ShopReferralService::attachReferrerOnShopRegistration(
                $user,
                $atelier,
                $fields['referral_code'] ?? $request->input('referral_code')
            );

            // انتساب بازاریاب (?mref=) — کد ۴ رقمی از فرانت
            $marketerCode = MarketingService::normalizeCode(
                $request->input('marketer_code') ?? $request->input('mref')
            );
            $marketerClaim = [
                'ok' => false,
                'final' => true,
                'message' => 'کد معرف ارسال نشده است.',
                'code' => null,
            ];
            if ($marketerCode !== null) {
                if (! \Illuminate\Support\Facades\Schema::hasTable('marketer_referrals')) {
                    $marketerClaim = [
                        'ok' => false,
                        'final' => true,
                        'message' => 'جدول marketer_referrals روی سرور ساخته نشده است.',
                        'code' => $marketerCode,
                    ];
                    \Log::error('marketer_referrals_table_missing');
                } else {
                    $visitorId = $request->input('marketer_visitor_id');
                    $visitorId = is_string($visitorId) && preg_match('/^[A-Za-z0-9\-]{8,64}$/', $visitorId)
                        ? $visitorId
                        : null;
                    try {
                        $marketerClaim = app(MarketingService::class)->claim($user->fresh(), $marketerCode, $visitorId);
                        $marketerClaim['code'] = $marketerCode;
                        if (! ($marketerClaim['ok'] ?? false)) {
                            \Log::warning('marketer_claim_failed_on_register', [
                                'user_id' => $user->id,
                                'atelier_id' => $user->atelier_id,
                                'code' => $marketerCode,
                                'claim' => $marketerClaim,
                            ]);
                        }
                    } catch (\Throwable $e) {
                        report($e);
                        $marketerClaim = [
                            'ok' => false,
                            'final' => true,
                            'message' => 'خطا در انتساب بازاریاب: '.$e->getMessage(),
                            'code' => $marketerCode,
                        ];
                    }
                }
            } else {
                \Log::info('marketer_claim_skipped_no_code', [
                    'user_id' => $user->id,
                    'atelier_id' => $user->atelier_id,
                    'raw' => $request->input('marketer_code') ?? $request->input('mref'),
                ]);
            }
        } elseif ($includesSenf && in_array(User::USER_TYPE_KEY['فروشگاه'], array_map('intval', (array) $request->input('type', [])), true)) {
            $atelierCode = $fields['atelier_code'] ?? $this->generateUniqueAtelierCode($fields['atelier_name'] ?? $fields['name'], (string) $fields['phone']);
            $address = $fields['atelier_address'] ?? '—';
            $businessLicense = $this->saveImageField(
                $request,
                'business_license',
                $nationalCode . '/business_license.jpeg'
            );

            $atelierPayload = [
                'name' => $fields['atelier_name'] ?? ($fields['name'] . ' ' . $fields['last_name']),
                'code' => $atelierCode,
                'address' => $address,
                'business_license' => $businessLicense,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('ateliers', 'project_type')) {
                $atelierPayload['project_type'] = \App\Support\ProjectType::SENF;
            }
            $atelier = Atelier::create($atelierPayload);
            $userUpdates = [
                'atelier_id' => $atelier->id,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'project_type')) {
                $userUpdates['project_type'] = \App\Support\ProjectType::SENF;
            }
            $user->update($userUpdates);
        } elseif ($includesSenf && \Illuminate\Support\Facades\Schema::hasColumn('users', 'project_type')) {
            $user->update(['project_type' => \App\Support\ProjectType::SENF]);
        }

        $user->load(['roles', 'atelier']);
        $token = $user->createToken('myapptoken')->plainTextToken;

        $shopFields = \App\Services\ShopStaffAccess::sessionFields($user);
        $userArr = $user->toArray();
        if (isset($userArr['atelier']) && is_array($userArr['atelier'])) {
            $userArr['atelier']['shop_features'] = $shopFields['shop_features'];
        }
        $payload = array_merge([
            'user' => array_merge($userArr, $shopFields),
            'token' => $token,
        ], $shopFields);
        if ($user->atelier) {
            $payload['shop_access'] = $user->atelier->accessStatusForApi();
        }
        if (isset($marketerClaim) && is_array($marketerClaim)) {
            $payload['marketer_claim'] = $marketerClaim;
        }

        return response($payload, 201);
    }

    private function placeholderImageBinary(): string
    {
        return base64_decode(self::PLACEHOLDER_JPEG_BASE64, true) ?: '';
    }

    private function saveImageField(Request $request, string $key, string $relativePath): string
    {
        $raw = $request->input($key);
        if (is_string($raw) && $raw !== '') {
            $parts = explode(',', $raw, 2);

            return ImageTools::saveFile($relativePath, base64_decode($parts[1] ?? $parts[0], true) ?: $this->placeholderImageBinary());
        }

        return ImageTools::saveFile($relativePath, $this->placeholderImageBinary());
    }

    private function makeUniqueSyntheticNationalCode(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?: '0';
        $base = str_pad(substr($digits, -10), 10, '0', STR_PAD_LEFT);
        for ($i = 0; $i < 500; $i++) {
            $candidate = $base;
            if ($i > 0) {
                $suffix = str_pad((string) (($i % 99) + 1), 2, '0', STR_PAD_LEFT);
                $candidate = substr($base, 0, 8) . $suffix;
            }
            if (! User::where('national_code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return str_pad((string) (time() % 10000000000), 10, '0', STR_PAD_LEFT);
    }

    private function generateUniqueAtelierCode(string $atelierName, string $phone): string
    {
        $slug = Str::slug($atelierName, '-');
        if ($slug === '') {
            $slug = 'shop';
        }
        $slug = substr($slug, 0, 40);
        $candidate = $slug;
        $n = 0;
        while (Atelier::where('code', $candidate)->exists()) {
            $n++;
            $candidate = substr($slug, 0, 32) . '-' . $n;
        }

        return $candidate;
    }

    public function login(Request $request)
    {
        $fields = $request->validate([
            'username' => 'required|string|digits:11',
            'password' => 'required|string',
        ]);

        // Check email
        $user = User::where('phone', $fields['username'])->first();

        // Check password
        if (! $user || ! Hash::check($fields['password'], $user->password)) {
            return response([
                'message' => 'اطلاعات وارد شده صحیح نیست',
            ], 401);
        }

        \App\Support\SenfAkasiAccess::ensureSuperAdminRole($user);

        $userProject = \Illuminate\Support\Facades\Schema::hasColumn('users', 'project_type')
            ? \App\Support\ProjectType::normalize($user->project_type)
            : \App\Support\ProjectType::SHOP;
        $requestedSenf = \App\Support\SenfAkasiAccess::requested($request);
        $requestedProject = $requestedSenf
            ? \App\Support\ProjectType::SENF
            : \App\Support\ProjectType::normalize($request->input('project_type'));

        if ($requestedSenf) {
            if (\App\Support\SenfAkasiAccess::isOilAccount($user)) {
                return response([
                    'message' => 'این حساب مربوط به تعویض روغن است. از مسیر /oil وارد شوید.',
                ], 403);
            }
            if (! \App\Support\SenfAkasiAccess::isSenfAccount($user)) {
                return response([
                    'message' => 'این حساب مربوط به فروشگاه است. از مسیر /admin وارد شوید.',
                ], 403);
            }
        } else {
            if ($userProject !== $requestedProject) {
                if ($userProject === \App\Support\ProjectType::OIL) {
                    return response([
                        'message' => 'این حساب مربوط به تعویض روغن است. از مسیر /oil وارد شوید.',
                    ], 403);
                }

                if ($userProject === \App\Support\ProjectType::SENF) {
                    return response([
                        'message' => 'این حساب مربوط به صنف عکاسی است. از مسیر /main وارد شوید.',
                    ], 403);
                }

                return response([
                    'message' => 'این حساب مربوط به فروشگاه است، نه تعویض روغن.',
                ], 403);
            }

            if (\App\Support\SenfAkasiAccess::isSenfAccount($user)
                && ! \App\Support\SenfAkasiAccess::isShopAccount($user)
                && ! \App\Support\SenfAkasiAccess::isPlatformAdmin($user)) {
                return response([
                    'message' => 'این حساب مربوط به صنف عکاسی است. از مسیر /main وارد شوید.',
                ], 403);
            }
        }

        $isAuditor = \App\Services\ShopStaffAccess::isAuditor($user);
        if (! $requestedSenf && $isAuditor) {
            $auditorError = \App\Services\ShopAuditorAccess::prepareLogin($user);
            if ($auditorError !== null) {
                return response(['message' => $auditorError, 'error' => $auditorError], 403);
            }
        }

        // وضعیت اعتبار فروشگاه در پاسخ (برای نمایش در فرانت) — ورود مسدود نمی‌شود
        $loginError = $requestedSenf ? null : \App\Services\ShopStaffAccess::assertStaffMayLogin($user);
        if ($loginError !== null) {
            return response(['message' => $loginError, 'error' => $loginError], 403);
        }

        $shopAccess = null;
        if ($user->atelier_id) {
            $atelier = Atelier::find($user->atelier_id);
            if ($atelier) {
                $shopAccess = $atelier->accessStatusForApi();
            }
        }

        $token = $user->createToken('myapptoken')->plainTextToken;

        if ($requestedSenf) {
            \App\Services\SenfAdminSmsQuotaService::ensureGift($user);
        }

        $user->load(['roles', 'atelier', 'city']);

        $shopFields = \App\Services\ShopStaffAccess::sessionFields($user);
        $userArr = $user->toArray();
        if (isset($userArr['atelier']) && is_array($userArr['atelier'])) {
            $userArr['atelier']['shop_features'] = $shopFields['shop_features'];
        }
        $payload = array_merge([
            'user' => array_merge($userArr, $shopFields),
            'token' => $token,
        ], $shopFields);
        if ($shopAccess !== null) {
            $payload['shop_access'] = $shopAccess;
        }
        if ($requestedSenf) {
            $payload['sms_quota'] = \App\Services\SenfAdminSmsQuotaService::summary($user);
            $payload['user']['sms_quota'] = $payload['sms_quota'];
        }
        if ($isAuditor && count($shopFields['auditor_shops'] ?? []) > 1) {
            $payload['requires_shop_selection'] = true;
            $payload['user']['requires_shop_selection'] = true;
        }

        return response($payload, 201);
    }

    public function logout(Request $request)
    {
        auth()->user()->tokens()->delete();

        return [
            'message' => 'Logged out',
        ];
    }

    /**
     * فراموشی رمز — مرحله ۱: ارسال کد تأیید به شماره موبایل.
     */
    public function sendForgotPasswordCode(Request $request)
    {
        $this->mergeForgotPasswordPhoneAliases($request);

        $data = $request->validate([
            'phone' => 'required|numeric|digits:11',
        ]);
        $phone = $data['phone'];

        $user = User::where('phone', $phone)->first();
        if (! $user) {
            return response()->json([
                'message' => 'کاربری با این شماره موبایل یافت نشد.',
            ], 404);
        }

        $cooldownKey = self::FORGOT_PASSWORD_OTP_COOLDOWN_PREFIX.$phone;
        $lastSent = Cache::get($cooldownKey);
        if ($lastSent !== null && (time() - (int) $lastSent) < self::FORGOT_PASSWORD_OTP_RESEND_SECONDS) {
            $wait = self::FORGOT_PASSWORD_OTP_RESEND_SECONDS - (time() - (int) $lastSent);

            return response([
                'message' => 'لطفاً قبل از درخواست مجدد چند لحظه صبر کنید.',
                'retry_after_seconds' => max(1, $wait),
            ], 429);
        }

        $code = (string) mt_rand(10000, 99999);
        Cache::put(
            self::FORGOT_PASSWORD_OTP_PREFIX.$phone,
            $code,
            now()->addMinutes(self::FORGOT_PASSWORD_OTP_TTL_MINUTES)
        );
        Cache::put($cooldownKey, time(), now()->addMinutes(self::FORGOT_PASSWORD_OTP_TTL_MINUTES + 1));

        $text = 'کد بازیابی رمز عبور: '.$code;
        $smsResult = SmsTools::sendSms($phone, $text);

        return response([
            'message' => 'کد تأیید به شمارهٔ شما ارسال شد.',
            'expires_in_minutes' => self::FORGOT_PASSWORD_OTP_TTL_MINUTES,
            'smsResult' => $smsResult,
        ], 201);
    }

    /**
     * فراموشی رمز — مرحله ۲: تأیید کد و ذخیره رمز جدید.
     */
    public function confirmForgotPassword(Request $request)
    {
        $this->mergeForgotPasswordPhoneAliases($request);
        $this->mergeForgotPasswordCodeAliases($request);

        $fields = $request->validate([
            'phone' => 'required|numeric|digits:11',
            'verification_code' => 'required|numeric|digits:5',
            'password' => 'required|string|min:6|max:255|confirmed',
        ]);

        $phone = $fields['phone'];
        $expected = Cache::get(self::FORGOT_PASSWORD_OTP_PREFIX.$phone);
        if ($expected === null || (string) $expected !== (string) $fields['verification_code']) {
            return response()->json([
                'message' => $expected === null
                    ? 'کد تأیید منقضی شده است. دوباره درخواست کد بدهید.'
                    : 'کد تأیید اشتباه است.',
            ], 422);
        }

        $user = User::where('phone', $phone)->first();
        if (! $user) {
            return response()->json([
                'message' => 'کاربری با این شماره موبایل یافت نشد.',
            ], 404);
        }

        $user->update([
            'password' => Hash::make($fields['password']),
        ]);

        $user->tokens()->delete();

        Cache::forget(self::FORGOT_PASSWORD_OTP_PREFIX.$phone);
        Cache::forget(self::FORGOT_PASSWORD_OTP_COOLDOWN_PREFIX.$phone);

        return response([
            'message' => 'رمز عبور با موفقیت تغییر کرد. می‌توانید وارد شوید.',
        ], 200);
    }

    /**
     * POST /api/reset-password — اگر کد OTP و رمز جدید باشد همان confirm؛ وگرنه روش قدیمی کد ملی.
     */
    public function resetPassword(Request $request)
    {
        if ($this->isForgotPasswordSendCodeRequest($request)) {
            return $this->sendForgotPasswordCode($request);
        }

        if ($this->isForgotPasswordOtpRequest($request)) {
            return $this->confirmForgotPassword($request);
        }

        return $this->resetPasswordByNationalCode($request);
    }

    /**
     * بازیابی قدیمی با کد ملی.
     */
    protected function resetPasswordByNationalCode(Request $request)
    {
        $fields = $request->validate([
            'username' => 'required|string|digits:11',
            'nationalCode' => 'required|string|digits:10',
        ]);
        $user = User::where('phone', $fields['username'])->where('national_code', $fields['nationalCode'])->first();

        if (! $user) {
            return response([
                'message' => 'کاربر یافت نشد',
            ], 400);
        }
        $password = mt_rand(100000, 999999);

        $text = "رمز عبور شما : $password";
        $user->update([
            'password' => Hash::make($password),
        ]);
        $balance = SmsTools::sendSms($user->phone, $text);

        return response([
            'message' => 'پسوورد ارسال شد',
            'smsResult' => $balance,
        ], 201);
    }

    protected function isForgotPasswordSendCodeRequest(Request $request): bool
    {
        $this->mergeForgotPasswordPhoneAliases($request);

        return $request->filled('phone')
            && ! $request->filled('verification_code')
            && ! $request->filled('code')
            && ! $request->filled('password')
            && ! $request->filled('nationalCode');
    }

    protected function isForgotPasswordOtpRequest(Request $request): bool
    {
        return $request->filled('verification_code')
            || $request->filled('code')
            || $request->filled('password')
            || $request->filled('password_confirmation');
    }

    protected function mergeForgotPasswordPhoneAliases(Request $request): void
    {
        if (! $request->filled('phone') && $request->filled('username')) {
            $request->merge(['phone' => $request->input('username')]);
        }
    }

    protected function mergeForgotPasswordCodeAliases(Request $request): void
    {
        if (! $request->filled('verification_code') && $request->filled('code')) {
            $request->merge(['verification_code' => $request->input('code')]);
        }
    }
}
