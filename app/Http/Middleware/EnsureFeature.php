<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Services\ActivityLogger;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;

/** Usage: feature:loyalty. 402 feature_locked when the tenant's entitlements don't include it. */
class EnsureFeature
{
    public function __construct(private readonly Entitlements $entitlements, private readonly ActivityLogger $activity) {}

    public function handle(Request $request, Closure $next, string $key): mixed
    {
        $tenantId = TenantContext::current();

        if (! $tenantId) {
            throw new ApiException('unauthenticated', 'Unauthenticated.', 401);
        }

        if (! $this->entitlements->allows($tenantId, $key)) {
            $this->activity->log('feature.locked_tapped', ['feature' => $key]);

            throw new ApiException('feature_locked', 'This feature is not part of your plan.', 402, ['feature' => $key]);
        }

        return $next($request);
    }
}
