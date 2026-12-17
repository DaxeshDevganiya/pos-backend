<?php

namespace App\Http\Controllers;

use App\Models\FeatureUsage;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

class EntitlementController extends Controller
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function show(): JsonResponse
    {
        $id = (int) TenantContext::current();
        $all = $this->entitlements->all($id);

        $periods = collect($all['features'])->where('type', 'limit')
            ->mapWithKeys(fn ($f) => [$f['id'] => $this->entitlements->period($f['period'], $all['tz'])]);
        $usage = FeatureUsage::where('tenant_id', $id)->whereIn('feature_id', $periods->keys())->get()
            ->filter(fn ($u) => $periods[$u->feature_id] === $u->period)->pluck('used_count', 'feature_id');

        $features = [];
        foreach ($all['features'] as $key => $f) {
            $used = $key === 'staff_users' ? $this->entitlements->used($id, $key) : (int) ($usage[$f['id']] ?? 0);
            $row = ['enabled' => $f['enabled'], 'source' => $f['source']];
            if ($f['type'] === 'limit') {
                $row += ['limit' => $f['limit'], 'used' => $used, 'remaining' => $f['limit'] === null ? null : max(0, $f['limit'] - $used)];
            }
            $features[$key] = $row;
        }

        return response()->json(['data' => ['plan' => $all['plan'], 'features' => $features], 'server_time' => now()->toIso8601String()]);
    }
}
