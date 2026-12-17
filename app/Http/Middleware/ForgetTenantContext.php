<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;

/** First middleware on every API request: nothing leaks from a previous request in the same process. */
class ForgetTenantContext
{
    public function handle(Request $request, Closure $next): mixed
    {
        TenantContext::forget();

        return $next($request);
    }
}
