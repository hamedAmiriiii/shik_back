<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountingServiceAddon;
use App\Models\AccountingServiceOffer;
use App\Models\Atelier;
use App\Models\Customer;
use App\Models\User;
use App\Services\AccountingServiceContractService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AccountingServiceAdminController extends Controller
{
    public function offers(Request $request, AccountingServiceContractService $service)
    {
        $this->requirePlatformAdmin($request);
        $this->assertTables();

        $query = AccountingServiceOffer::query()
            ->with(['atelier:id,name,address', 'items'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('atelier_id')) {
            $query->where('atelier_id', (int) $request->input('atelier_id'));
        }

        $term = $request->input('search', $request->input('q'));
        $searchDataModel = json_decode($request->input('searchFilterModel'));
        if (is_object($searchDataModel)) {
            $term = $searchDataModel->search
                ?? $searchDataModel->shop_name
                ?? $searchDataModel->employer_name
                ?? $term;
            if (isset($searchDataModel->status) && $searchDataModel->status !== '') {
                $query->where('status', $searchDataModel->status);
            }
        } elseif (is_string($searchDataModel) && $searchDataModel !== '') {
            $term = $searchDataModel;
        }

        if (is_string($term) && trim($term) !== '') {
            $term = trim($term);
            $query->where(function ($q) use ($term) {
                $q->where('employer_name', 'like', '%'.$term.'%')
                    ->orWhere('employer_phone', 'like', '%'.$term.'%')
                    ->orWhere('contract_number', 'like', '%'.$term.'%')
                    ->orWhereHas('atelier', function ($aq) use ($term) {
                        $aq->where('name', 'like', '%'.$term.'%');
                    });
            });
        }

        $perPage = (int) $request->input('per_page', 20);
        $perPage = $perPage > 0 ? min($perPage, 100) : 20;
        $paginator = $query->paginate($perPage);
        $paginator->withPath(url()->current());

        $rows = collect($paginator->items())->map(fn (AccountingServiceOffer $o) => $service->formatOffer($o));
        $payload = $paginator->toArray();
        $payload['data'] = $rows->values()->all();
        $payload['meta'] = array_merge($payload['meta'] ?? [], [
            'statuses' => AccountingServiceOffer::STATUSES,
            'counts' => AccountingServiceOffer::query()
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
            'next_contract_number' => $service->nextContractNumber(),
        ]);

        return response($payload, 200);
    }

    public function showOffer(Request $request, AccountingServiceOffer $offer, AccountingServiceContractService $service)
    {
        $this->requirePlatformAdmin($request);
        $this->assertTables();

        return response(['data' => $service->formatOffer($offer->load(['items', 'atelier', 'contract']))], 200);
    }

    public function configureOffer(Request $request, AccountingServiceOffer $offer, AccountingServiceContractService $service)
    {
        $admin = $this->requirePlatformAdmin($request);
        $this->assertTables();

        $fields = $request->validate([
            'base_fee_rial' => 'nullable|integer|min:0',
            'base_fee_toman' => 'nullable|integer|min:0',
            'service_starts_on' => 'required|string|max:32',
            'service_ends_on' => 'nullable|string|max:32',
            'payment_day' => 'nullable|integer|min:1|max:28',
            'contract_number' => 'nullable|integer|min:1',
            'employer_name' => 'nullable|string|max:255',
            'employer_national_id' => 'nullable|string|max:20',
            'employer_address' => 'nullable|string|max:255',
            'employer_phone' => 'nullable|string|max:20',
            'admin_note' => 'nullable|string|max:2000',
            'items' => 'nullable|array',
            'items.*.addon_id' => 'nullable|integer',
            'items.*.title' => 'required_with:items|string|max:255',
            'items.*.price_rial' => 'nullable|integer|min:0',
            'items.*.price_toman' => 'nullable|integer|min:0',
            'items.*.sort_order' => 'nullable|integer|min:0',
        ]);

        $startsOn = AccountingServiceContractService::normalizeDateInput($fields['service_starts_on'] ?? null);
        if (! $startsOn) {
            return response(['message' => 'تاریخ شروع نامعتبر است. نمونه: ۱۴۰۵/۰۸/۲۳ یا 2026-11-14'], 422);
        }
        $endsOn = null;
        if (! empty($fields['service_ends_on'])) {
            $endsOn = AccountingServiceContractService::normalizeDateInput($fields['service_ends_on']);
            if (! $endsOn) {
                return response(['message' => 'تاریخ پایان نامعتبر است.'], 422);
            }
            if ($endsOn < $startsOn) {
                return response(['message' => 'تاریخ پایان باید بعد از شروع باشد.'], 422);
            }
        }
        $fields['service_starts_on'] = $startsOn;
        $fields['service_ends_on'] = $endsOn;

        $baseRial = isset($fields['base_fee_rial'])
            ? (int) $fields['base_fee_rial']
            : (isset($fields['base_fee_toman']) ? ((int) $fields['base_fee_toman']) * 10 : 0);

        $items = [];
        foreach ($fields['items'] ?? [] as $i => $row) {
            $priceRial = isset($row['price_rial'])
                ? (int) $row['price_rial']
                : (isset($row['price_toman']) ? ((int) $row['price_toman']) * 10 : 0);
            $items[] = [
                'addon_id' => $row['addon_id'] ?? null,
                'title' => $row['title'],
                'price_rial' => $priceRial,
                'sort_order' => $row['sort_order'] ?? $i,
            ];
        }

        try {
            $updated = $service->configureOffer($offer, array_merge($fields, [
                'base_fee_rial' => $baseRial,
            ]), $items, $admin);
        } catch (RuntimeException $e) {
            return response(['message' => $e->getMessage()], 422);
        }

        return response([
            'message' => 'تنظیمات قرارداد ذخیره شد. مدیر فروشگاه می‌تواند آن را امضا کند.',
            'data' => $service->formatOffer($updated),
        ], 200);
    }

    public function createOfferForShop(Request $request, AccountingServiceContractService $service)
    {
        $admin = $this->requirePlatformAdmin($request);
        $this->assertTables();

        $fields = $request->validate([
            'atelier_id' => 'required|integer|exists:ateliers,id',
        ]);

        $atelierId = (int) $fields['atelier_id'];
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
            return response([
                'message' => 'برای این فروشگاه پیشنهاد/قرارداد باز وجود دارد.',
                'data' => $service->formatOffer($existing->load(['items', 'atelier'])),
            ], 200);
        }

        $party = $service->resolvePartyDefaults($atelierId);
        $offer = AccountingServiceOffer::create([
            'atelier_id' => $atelierId,
            'status' => AccountingServiceOffer::STATUS_REQUESTED,
            'payment_day' => 24,
            'employer_name' => $party['employer_name'],
            'employer_national_id' => $party['employer_national_id'],
            'employer_address' => $party['employer_address'],
            'employer_phone' => $party['employer_phone'],
            'requested_at' => now(),
            'requested_by_user_id' => $admin->id,
        ]);

        return response([
            'message' => 'پیشنهاد ایجاد شد.',
            'data' => $service->formatOffer($offer->load(['items', 'atelier'])),
        ], 201);
    }

    public function cancelOffer(Request $request, AccountingServiceOffer $offer)
    {
        $this->requirePlatformAdmin($request);
        $this->assertTables();

        if ($offer->status === AccountingServiceOffer::STATUS_SIGNED) {
            return response(['message' => 'قرارداد امضاشده را نمی‌توان لغو کرد.'], 422);
        }

        $offer->update(['status' => AccountingServiceOffer::STATUS_CANCELLED]);

        return response(['message' => 'درخواست لغو شد.'], 200);
    }

    public function shops(Request $request)
    {
        $this->requirePlatformAdmin($request);

        $term = trim((string) $request->input('search', $request->input('q', '')));
        $query = Atelier::query()->select(['id', 'name', 'address'])->orderBy('name');
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', '%'.$term.'%')
                    ->orWhere('id', $term);
            });
        }

        return response(['data' => $query->limit(50)->get()], 200);
    }

    public function addons(Request $request, AccountingServiceContractService $service)
    {
        $this->requirePlatformAdmin($request);
        $this->assertAddonTable();

        $includeInactive = $request->boolean('include_inactive', true);
        $addons = AccountingServiceAddon::query()
            ->when(! $includeInactive, fn ($q) => $q->active())
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response(['data' => $service->formatAddons($addons)], 200);
    }

    public function storeAddon(Request $request, AccountingServiceContractService $service)
    {
        $this->requirePlatformAdmin($request);
        $this->assertAddonTable();

        $fields = $this->validatedAddon($request);
        $addon = AccountingServiceAddon::create($fields);

        return response(['data' => $service->formatAddons([$addon])[0]], 201);
    }

    public function updateAddon(Request $request, AccountingServiceAddon $addon, AccountingServiceContractService $service)
    {
        $this->requirePlatformAdmin($request);
        $this->assertAddonTable();

        $fields = $this->validatedAddon($request, true);
        if ($fields !== []) {
            $addon->update($fields);
        }

        return response(['data' => $service->formatAddons([$addon->fresh()])[0]], 200);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedAddon(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $fields = $request->validate([
            'title' => $required.'|string|max:255',
            'price_rial' => 'nullable|integer|min:0',
            'price_toman' => 'nullable|integer|min:0',
            'is_active' => 'sometimes|boolean',
            'sort_order' => 'sometimes|integer|min:0|max:9999',
        ]);

        if (isset($fields['price_rial'])) {
            // keep
        } elseif (isset($fields['price_toman'])) {
            $fields['price_rial'] = ((int) $fields['price_toman']) * 10;
        } elseif (! $partial) {
            $fields['price_rial'] = 0;
        }
        unset($fields['price_toman']);

        return $fields;
    }

    protected function assertTables(): void
    {
        if (! AccountingServiceContractService::tablesReady()) {
            abort(response()->json(['message' => 'جدول قرارداد حسابداری وجود ندارد. فایل SQL را اجرا کنید.'], 503));
        }
    }

    protected function assertAddonTable(): void
    {
        if (! Schema::hasTable('accounting_service_addons')) {
            abort(response()->json(['message' => 'جدول آیتم‌های اضافه وجود ندارد. فایل SQL را اجرا کنید.'], 503));
        }
    }

    protected function requirePlatformAdmin(Request $request): User
    {
        $actor = $this->shopRequestActor($request);
        if ($actor instanceof Customer) {
            abort(response()->json(['message' => 'این عملیات فقط برای ادمین است.'], 403));
        }
        if (! $actor instanceof User) {
            abort(response()->json(['message' => 'لطفاً وارد شوید.'], 401));
        }
        if (! $actor->roles()->where('id', User::USER_TYPE_KEY['ادمین'])->exists()) {
            abort(response()->json(['message' => 'فقط ادمین می‌تواند این بخش را مدیریت کند.'], 403));
        }

        return $actor;
    }
}
