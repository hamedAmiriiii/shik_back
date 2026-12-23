<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GatewayPayment;
use App\Models\SmsPackage;
use App\Services\GatewayPaymentService;
use App\Services\SenfAdminSmsQuotaService;
use App\Services\ShopSmsQuotaService;
use App\Support\SenfAkasiAccess;
use Illuminate\Http\Request;
use RuntimeException;

class SenfAdminSmsController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        SenfAkasiAccess::ensureSenfAdmin($user);

        return response(SenfAdminSmsQuotaService::summary($user), 200);
    }

    public function packages(Request $request)
    {
        $user = $request->user();
        SenfAkasiAccess::ensureSenfAdmin($user);
        if (! SenfAkasiAccess::isSenfCityAdmin($user)) {
            return response(['message' => 'خرید بسته پیامکی برای ادمین شهری است.'], 403);
        }

        $packages = SmsPackage::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (SmsPackage $package) {
                return [
                    'id' => $package->id,
                    'name' => $package->name,
                    'sms_count' => $package->sms_count,
                    'price_rial' => $package->price_rial,
                    'price_toman' => $package->price_rial !== null ? (int) ($package->price_rial / 10) : null,
                    'sort_order' => $package->sort_order,
                    'is_active' => (bool) $package->is_active,
                ];
            });

        return response([
            'data' => $packages,
            'sms_packages' => $packages,
            'chars_per_sms' => ShopSmsQuotaService::CHARS_PER_SMS_PART,
            'gateways' => [
                ['id' => GatewayPayment::GATEWAY_ZARINPAL, 'name' => 'زرین‌پال'],
                ['id' => GatewayPayment::GATEWAY_SEP, 'name' => 'سامان کیش (SEP)'],
            ],
            'default_gateway' => GatewayPayment::GATEWAY_ZARINPAL,
            'quota' => SenfAdminSmsQuotaService::summary($user),
        ], 200);
    }

    public function purchase(Request $request, SmsPackage $smsPackage, GatewayPaymentService $payments)
    {
        $user = $request->user();
        SenfAkasiAccess::ensureSenfAdmin($user);
        if (! SenfAkasiAccess::isSenfCityAdmin($user)) {
            return response(['message' => 'خرید بسته پیامکی برای ادمین شهری است.'], 403);
        }
        if (! $smsPackage->is_active) {
            return response(['message' => 'این بسته فعال نیست.'], 422);
        }

        $fields = $request->validate([
            'return_url' => 'nullable|string|max:1024',
            'gateway' => 'nullable|string|in:'.implode(',', GatewayPayment::gateways()),
        ]);

        try {
            $payload = $payments->start(
                0,
                (int) $user->id,
                GatewayPayment::TYPE_SENF_SMS_PACKAGE,
                (int) $smsPackage->id,
                $fields['return_url'] ?? null,
                $user->phone ?? null,
                $fields['gateway'] ?? GatewayPayment::GATEWAY_ZARINPAL
            );
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage()], 422);
        }

        $gateway = $payload['gateway'] ?? 'zarinpal';
        $label = $gateway === 'sep' ? 'سامان کیش' : 'زرین‌پال';

        return response([
            'message' => 'به درگاه '.$label.' هدایت شوید.',
            'payment' => $payload,
            'payment_url' => $payload['payment_url'],
            'authority' => $payload['authority'] ?? null,
            'gateway' => $gateway,
        ], 201);
    }
}
