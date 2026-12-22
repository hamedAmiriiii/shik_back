<?php

namespace App\Http\Middleware;

use App\Support\SenfSchema;
use Closure;
use Illuminate\Http\Request;

class EnsureSenfSchema
{
    public function handle(Request $request, Closure $next)
    {
        try {
            SenfSchema::ensure();
        } catch (\Throwable $e) {
            report($e);
        }

        return $next($request);
    }
}
