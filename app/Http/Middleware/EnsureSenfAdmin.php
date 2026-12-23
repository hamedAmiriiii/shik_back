<?php

namespace App\Http\Middleware;

use App\Support\SenfAkasiAccess;
use Closure;
use Illuminate\Http\Request;

class EnsureSenfAdmin
{
    public function handle(Request $request, Closure $next)
    {
        SenfAkasiAccess::ensureSenfAdmin($request->user());
        \App\Services\SenfAdminSmsQuotaService::ensureGift($request->user());

        return $next($request);
    }
}
