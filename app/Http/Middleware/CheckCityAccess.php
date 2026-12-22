<?php

namespace App\Http\Middleware;

use App\Models\Ceremony;
use App\Models\Garden;
use App\Models\Leave;
use App\Models\Talar;
use App\Models\User;
use App\Support\SenfAkasiAccess;
use Closure;
use Illuminate\Http\Request;

class CheckCityAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        SenfAkasiAccess::ensureSenfAdmin($user);

        if (SenfAkasiAccess::isSenfSuperAdmin($user)) {
            return $next($request);
        }

        $parameters = $request->route()?->parameters() ?? [];

        foreach (['atelier', 'cameraman'] as $resource) {
            $model = $parameters[$resource] ?? null;
            if ($model instanceof User) {
                SenfAkasiAccess::assertCityAccess($user, $model->city_id);
            }
        }

        foreach (['talar' => Talar::class, 'garden' => Garden::class] as $resource => $class) {
            $model = $parameters[$resource] ?? null;
            if ($model instanceof $class) {
                SenfAkasiAccess::assertCityAccess($user, $model->city_id);
            }
        }

        $ceremony = $parameters['ceremony'] ?? null;
        if ($ceremony instanceof Ceremony) {
            SenfAkasiAccess::assertCeremonyCityAccess($user, $ceremony);
        }

        $leave = $parameters['leave'] ?? null;
        if ($leave instanceof Leave) {
            $leave->loadMissing('user');
            SenfAkasiAccess::assertCityAccess($user, $leave->user->city_id ?? null, 'شما مجوز دسترسی به این مرخصی را ندارید.');
        }

        return $next($request);
    }
}
