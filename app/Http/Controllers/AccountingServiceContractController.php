<?php

namespace App\Http\Controllers;

use App\Models\AccountingServiceContract;
use App\Models\AccountingServiceInvoice;
use App\Models\AccountingServiceOffer;
use App\Models\GatewayPayment;
use App\Models\User;
use App\Services\AccountingServiceContractService;
use App\Services\GatewayPaymentService;
use App\Services\ShopStaffAccess;
use App\Tools\SmsTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class AccountingServiceContractController extends Controller
{
    private const OTP_PREFIX = 'accounting_service_otp:';

    private const OTP_SENT_AT_PREFIX = 'accounting_service_otp_sent_at:';

    private const OTP_ATTEMPTS_PREFIX = 'accounting_service_otp_attempts:';

    private const OTP_TTL_MINUTES = 10;

    private const OTP_RESEND_SECONDS = 60;

    private const OTP_MAX_ATTEMPTS = 5;

    public function show(Request $request, AccountingServiceContractService $service)
    {
        $user = $this->requireOwner($request);
        $atelierId = (int) $user->atelier_id;
        $this->assertTables();

        $offer = AccountingServiceOffer::query()
            ->with(['items', 'atelier', 'contract.invoices'])
            ->where('atelier_id', $atelierId)
            ->whereIn('status', [
                AccountingServiceOffer::STATUS_REQUESTED,
                AccountingServiceOffer::STATUS_CONFIGURED,
                AccountingServiceOffer::STATUS_SIGNED,
            ])
            ->orderByDesc('id')
            ->first();

        $contract = AccountingServiceContract::query()
            ->with('invoices')
            ->where('atelier_id', $atelierId)
            ->where('status', AccountingServiceContract::STATUS_ACTIVE)
            ->orderByDesc('id')
            ->first();

        $invoices = [];
        if ($contract) {
            $invoices = $contract->invoices->map(fn ($inv) => $service->formatInvoice($inv))->values()->all();
        }

        return response([
            'has_offer' => $offer !== null,
            'offer' => $offer ? $service->formatOffer($offer, $user) : null,
            'contract' => $contract ? [
                'id' => $contract->id,
                'contract_number' => $contract->contract_number,
                'monthly_fee_rial' => (int) $contract->monthly_fee_rial,
                'monthly_fee_toman' => (int) floor(((int) $contract->monthly_fee_rial) / 10),
                'service_starts_on' => optional($contract->service_starts_on)->format('Y-m-d'),
                'service_starts_on_jalali' => AccountingServiceContractService::toJalaliDate($contract->service_starts_on),
                'service_ends_on' => optional($contract->service_ends_on)->format('Y-m-d'),
                'service_ends_on_jalali' => AccountingServiceContractService::toJalaliDate($contract->service_ends_on),
                'payment_day' => (int) $contract->payment_day,
                'signed_at' => optional($contract->signed_at)->toIso8601String(),
                'status' => $contract->status,
                'snapshot' => $contract->snapshot,
            ] : null,
            'invoices' => $invoices,
            'can_request' => $offer === null,
            'party_defaults' => $service->resolvePartyDefaults($atelierId, $user),
            'contract_version' => AccountingServiceContractService::VERSION,
        ], 200);
    }

    public function request(Request $request, AccountingServiceContractService $service)
    {
        $user = $this->requireOwner($request);
        $this->assertTables();

        try {
            $offer = $service->requestForShop((int) $user->atelier_id, $user);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'درخواست شما ثبت شد. پس از تنظیم هزینه توسط ادمین، قرارداد برای امضا نمایش داده می‌شود.',
            'offer' => $service->formatOffer($offer, $user),
        ], 201);
    }

    public function sendCode(Request $request, AccountingServiceContractService $service)
    {
        $user = $this->requireOwner($request);
        $this->assertTables();

        $offer = $this->findConfigurableOffer((int) $user->atelier_id);
        if (! $offer) {
            return response(['message' => 'پیشنهاد قابل امضا یافت نشد.'], 404);
        }

        $phone = (string) $user->phone;
        if ($phone === '') {
            return response(['message' => 'شمارهٔ موبایل برای این حساب ثبت نشده است.'], 422);
        }

        $sentKey = self::OTP_SENT_AT_PREFIX.$user->id;
        $lastSent = Cache::get($sentKey);
        if ($lastSent !== null && (time() - (int) $lastSent) < self::OTP_RESEND_SECONDS) {
            $wait = self::OTP_RESEND_SECONDS - (time() - (int) $lastSent);

            return response([
                'message' => 'لطفاً قبل از درخواست مجدد چند لحظه صبر کنید.',
                'retry_after_seconds' => max(1, $wait),
            ], 429);
        }

        $code = (string) random_int(10000, 99999);
        $expiresAt = now()->addMinutes(self::OTP_TTL_MINUTES);
        Cache::put(self::OTP_PREFIX.$user->id, $code, $expiresAt);
        Cache::forget(self::OTP_ATTEMPTS_PREFIX.$user->id);
        Cache::put($sentKey, time(), $expiresAt);

        SmsTools::sendSms($phone, 'کد تأیید قرارداد حسابداری وبینو: '.$code);

        return response([
            'message' => 'کد تأیید به شمارهٔ شما ارسال شد.',
            'retry_after_seconds' => self::OTP_RESEND_SECONDS,
            'masked_phone' => substr($phone, 0, 4).'***'.substr($phone, -4),
            'offer' => $service->formatOffer($offer, $user),
        ], 201);
    }

    public function accept(Request $request, AccountingServiceContractService $service)
    {
        $data = $request->validate([
            'code' => 'required|numeric|digits:5',
            'agree' => 'accepted',
        ], [
            'agree.accepted' => 'برای ادامه باید متن قرارداد را بپذیرید.',
        ]);

        $user = $this->requireOwner($request);
        $this->assertTables();

        $offer = $this->findConfigurableOffer((int) $user->atelier_id);
        if (! $offer) {
            return response(['message' => 'پیشنهاد قابل امضا یافت نشد.'], 404);
        }

        $attemptsKey = self::OTP_ATTEMPTS_PREFIX.$user->id;
        $attempts = (int) Cache::get($attemptsKey, 0);
        $expected = Cache::get(self::OTP_PREFIX.$user->id);

        if ($expected === null) {
            return response(['message' => 'کد تأیید منقضی شده است. دوباره درخواست کد بدهید.'], 422);
        }
        if ($attempts >= self::OTP_MAX_ATTEMPTS) {
            Cache::forget(self::OTP_PREFIX.$user->id);

            return response(['message' => 'تعداد تلاش‌های اشتباه زیاد بود. دوباره درخواست کد بدهید.'], 429);
        }
        if (! hash_equals((string) $expected, (string) $data['code'])) {
            Cache::put($attemptsKey, $attempts + 1, now()->addMinutes(self::OTP_TTL_MINUTES));

            return response(['message' => 'کد تأیید اشتباه است.'], 422);
        }

        try {
            $contract = $service->acceptOffer(
                $offer,
                $user,
                (string) $request->ip(),
                $request->userAgent()
            );
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage()], 422);
        }

        Cache::forget(self::OTP_PREFIX.$user->id);
        Cache::forget($attemptsKey);
        Cache::forget(self::OTP_SENT_AT_PREFIX.$user->id);

        return response([
            'message' => 'قرارداد حسابداری با موفقیت امضا شد.',
            'accepted' => true,
            'contract_id' => $contract->id,
            'invoices' => $contract->invoices->map(fn ($inv) => $service->formatInvoice($inv))->values()->all(),
        ], 200);
    }

    public function payInvoice(Request $request, AccountingServiceInvoice $invoice, GatewayPaymentService $payments)
    {
        $user = $this->requireOwner($request);
        $this->assertTables();

        if ((int) $invoice->atelier_id !== (int) $user->atelier_id) {
            return response(['message' => 'این فاکتور متعلق به فروشگاه شما نیست.'], 403);
        }
        if (! $invoice->isPayable()) {
            return response(['message' => 'این فاکتور قابل پرداخت نیست.'], 422);
        }

        $fields = $request->validate([
            'return_url' => 'nullable|string|max:1024',
            'gateway' => 'nullable|string|in:'.implode(',', GatewayPayment::gateways()),
        ]);

        try {
            $payload = $payments->start(
                (int) $user->atelier_id,
                (int) $user->id,
                GatewayPayment::TYPE_ACCOUNTING_SERVICE_INVOICE,
                (int) $invoice->id,
                $fields['return_url'] ?? null,
                $user->phone ?? null,
                $fields['gateway'] ?? GatewayPayment::GATEWAY_ZARINPAL
            );
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'به درگاه پرداخت هدایت شوید.',
            'payment' => $payload,
            'payment_url' => $payload['payment_url'] ?? null,
            'authority' => $payload['authority'] ?? null,
            'gateway' => $payload['gateway'] ?? null,
        ], 201);
    }

    protected function findConfigurableOffer(int $atelierId): ?AccountingServiceOffer
    {
        return AccountingServiceOffer::query()
            ->with(['items', 'atelier'])
            ->where('atelier_id', $atelierId)
            ->where('status', AccountingServiceOffer::STATUS_CONFIGURED)
            ->orderByDesc('id')
            ->first();
    }

    protected function requireOwner(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->atelier_id) {
            abort(response()->json(['message' => 'فروشگاهی برای این حساب ثبت نشده است.'], 404));
        }
        if (ShopStaffAccess::isPlatformAdmin($user)) {
            abort(response()->json(['message' => 'این بخش برای مدیر فروشگاه است.'], 403));
        }
        if (! ShopStaffAccess::isOwner($user)) {
            abort(response()->json(['message' => 'فقط مدیر فروشگاه می‌تواند قرارداد حسابداری را مدیریت کند.'], 403));
        }

        return $user;
    }

    protected function assertTables(): void
    {
        if (! AccountingServiceContractService::tablesReady()) {
            abort(response()->json(['message' => 'جدول قرارداد حسابداری وجود ندارد. با پشتیبانی تماس بگیرید.'], 503));
        }
    }
}
