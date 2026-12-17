<?php

namespace App\Http\Middleware;

use App\Enums\TenantStatus;
use App\Exceptions\ApiException;
use App\Models\Device;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** After auth:sanctum: pins the request to the token owner's tenant (and device) for the tenant scope. */
class ResolveTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        $actor = Auth::guard('sanctum')->user();
        $tenantId = $actor?->getAttribute('tenant_id');

        if (! $tenantId) {
            throw new ApiException('unauthenticated', 'Unauthenticated.', 401);
        }

        $device = $actor instanceof Device ? $actor : $this->deviceFromToken($actor, (int) $tenantId);
        $token = method_exists($actor, 'currentAccessToken') ? $actor->currentAccessToken() : null;

        if ($device && ! $device->is_active) {
            $token?->delete();
            throw new ApiException('device_revoked', 'This device has been removed.', 401);
        }

        if ($actor instanceof User && ! $actor->is_active) {
            $token?->delete();
            throw new ApiException('account_disabled', 'This account is disabled.', 403);
        }

        $status = Tenant::query()->whereKey($tenantId)->value('status');

        if ($status !== TenantStatus::Active) {
            throw new ApiException('tenant_suspended', 'This account is not active.', 403);
        }

        TenantContext::set((int) $tenantId);
        $request->attributes->set('device_id', $device?->getKey());
        $request->attributes->set('outlet_id', $device ? $device->outlet_id : $actor->getAttribute('outlet_id'));

        return $next($request);
    }

    private function deviceFromToken(Authenticatable $actor, int $tenantId): ?Device
    {
        $token = method_exists($actor, 'currentAccessToken') ? $actor->currentAccessToken() : null;

        foreach ($token->abilities ?? [] as $ability) {
            if (preg_match('/^device:(\d+)$/', $ability, $m)) {
                return Device::withoutGlobalScopes()->where('tenant_id', $tenantId)->find((int) $m[1]);
            }
        }

        return null;
    }
}
