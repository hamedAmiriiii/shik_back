<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ProjectType;
use App\Support\SenfAkasiAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class SenfAdminController extends Controller
{
    public function index(Request $request)
    {
        SenfAkasiAccess::ensureSenfSuperAdmin($request->user());

        $query = User::query()
            ->with(['roles', 'city'])
            ->whereHas('roles', function ($q) {
                $q->where('id', User::USER_TYPE_KEY['ادمین']);
            })
            ->where('phone', '!=', SenfAkasiAccess::SUPER_ADMIN_PHONE);

        if ($request->filled('city_id')) {
            $query->where('city_id', (int) $request->input('city_id'));
        }

        $searchDataModel = json_decode((string) $request->input('searchFilterModel'));
        if ($searchDataModel && is_object($searchDataModel)) {
            $query->where(function ($q) use ($searchDataModel) {
                if (! empty($searchDataModel->name)) {
                    $q->where('name', 'like', '%'.$searchDataModel->name.'%')
                        ->orWhere('last_name', 'like', '%'.$searchDataModel->name.'%');
                }
                if (! empty($searchDataModel->last_name)) {
                    $q->orWhere('last_name', 'like', '%'.$searchDataModel->last_name.'%');
                }
                if (! empty($searchDataModel->phone)) {
                    $q->orWhere('phone', 'like', '%'.$searchDataModel->phone.'%');
                }
            });
        }

        $admins = $query->orderByDesc('id')->paginate();

        return response($admins);
    }

    public function store(Request $request)
    {
        SenfAkasiAccess::ensureSenfSuperAdmin($request->user());

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'phone' => 'required|numeric|digits:11|unique:users,phone',
            'password' => 'required|string|min:6|max:255',
            'city_id' => 'required|numeric|exists:cities,id',
        ]);

        $phone = SenfAkasiAccess::normalizePhone($fields['phone']);
        if ($phone === SenfAkasiAccess::SUPER_ADMIN_PHONE) {
            return response()->json(['message' => 'این شماره متعلق به سوپرادمین است.'], 422);
        }

        $payload = [
            'name' => $fields['name'],
            'last_name' => $fields['last_name'],
            'phone' => $phone,
            'password' => bcrypt($fields['password']),
            'city_id' => (int) $fields['city_id'],
            'gender' => User::USER_GENDER_KEY['مرد'],
            'national_code' => $this->uniqueNationalCode($phone),
            'national_cart' => '-',
            'birth_certificate' => '-',
            'personality_image' => '-',
            'tech_certificate' => '-',
            'shop_staff_role' => null,
        ];
        if (Schema::hasColumn('users', 'project_type')) {
            $payload['project_type'] = ProjectType::SENF;
        }

        $user = User::create($payload);
        $user->roles()->syncWithoutDetaching([
            User::USER_TYPE_KEY['ادمین'] => ['status' => 'تایید شده'],
        ]);
        \App\Services\SenfAdminSmsQuotaService::ensureGift($user->fresh());
        $user->load(['roles', 'city']);

        return response($user, 201);
    }

    public function update(Request $request, User $user)
    {
        SenfAkasiAccess::ensureSenfSuperAdmin($request->user());
        $this->assertManagedCityAdmin($user);

        $fields = $request->validate([
            'city_id' => 'required|numeric|exists:cities,id',
            'name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'password' => 'nullable|string|min:6|max:255',
        ]);

        $update = ['city_id' => (int) $fields['city_id']];
        if (! empty($fields['name'])) {
            $update['name'] = $fields['name'];
        }
        if (! empty($fields['last_name'])) {
            $update['last_name'] = $fields['last_name'];
        }
        if (! empty($fields['password'])) {
            $update['password'] = bcrypt($fields['password']);
        }
        if (Schema::hasColumn('users', 'project_type')) {
            $update['project_type'] = ProjectType::SENF;
        }

        $user->update($update);
        $user->load(['roles', 'city']);

        return response($user);
    }

    public function destroy(Request $request, User $user)
    {
        SenfAkasiAccess::ensureSenfSuperAdmin($request->user());
        $this->assertManagedCityAdmin($user);

        $user->roles()->detach(User::USER_TYPE_KEY['ادمین']);
        $user->load(['roles', 'city']);

        return response([
            'message' => 'دسترسی ادمین برداشته شد.',
            'user' => $user,
        ]);
    }

    private function assertManagedCityAdmin(User $user): void
    {
        if (SenfAkasiAccess::isSenfSuperAdmin($user)) {
            abort(response()->json(['message' => 'سوپرادمین از این صفحه قابل تغییر نیست.'], 422));
        }
        if (! SenfAkasiAccess::hasAdminRole($user)) {
            abort(response()->json(['message' => 'این کاربر ادمین صنف نیست.'], 404));
        }
    }

    private function uniqueNationalCode(string $phone): string
    {
        $base = substr(preg_replace('/\D+/', '', $phone) ?: '0000000000', -10);
        $code = str_pad($base, 10, '0', STR_PAD_LEFT);
        $i = 0;
        while (User::where('national_code', $code)->exists()) {
            $i++;
            $code = str_pad((string) ((int) $base + $i), 10, '0', STR_PAD_LEFT);
        }

        return $code;
    }
}
