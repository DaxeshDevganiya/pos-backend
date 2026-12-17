<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\PlanFeature;
use Illuminate\Http\JsonResponse;

class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::where('is_active', true)->orderBy('sort')->get();
        $rows = PlanFeature::with('feature')->whereIn('plan_id', $plans->pluck('id'))->get()->groupBy('plan_id');

        return response()->json(['data' => $plans->map(fn (Plan $p) => [
            'code' => $p->code, 'name' => $p->name, 'price_monthly' => $p->price_monthly,
            'price_yearly' => $p->price_yearly, 'trial_days' => $p->trial_days,
            'features' => ($rows[$p->id] ?? collect())->filter(fn ($r) => $r->feature->is_active)
                ->mapWithKeys(fn ($r) => [$r->feature->key => $r->enabled ? ($r->feature->type->value === 'limit' ? ['limit' => $r->limit_value] : true) : false]),
        ])->values()]);
    }
}
