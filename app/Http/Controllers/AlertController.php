<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Services\ActivityLogger;
use App\Services\AlertEngine;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Alerts (Pro, feature theft_alerts): list, acknowledge, and per-tenant rule thresholds. */
class AlertController extends Controller
{
    /** Allowed config keys per rule type, with their validation. */
    private const RULE_KEYS = [
        'excess_cancellations' => ['max_per_day' => ['integer', 'min:1', 'max:100']],
        'excess_discount' => ['max_pct' => ['numeric', 'min:1', 'max:100'], 'max_amount' => ['numeric', 'min:1', 'max:100000']],
        'cash_mismatch' => ['short_amount' => ['numeric', 'min:0', 'max:100000']],
        'supplier_due' => ['days_ahead' => ['integer', 'min:0', 'max:30']],
        'tab_overdue' => ['days' => ['integer', 'min:1', 'max:365']],
        'unsynced_device' => ['hours' => ['integer', 'min:1', 'max:720']],
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'string', 'max:40'], 'open' => ['nullable', 'boolean'],
        ]);
        $alerts = Alert::query()
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('business_date', '>=', $v))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('business_date', '<=', $v))
            ->when($data['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($request->boolean('open'), fn ($q) => $q->whereNull('acknowledged_at'))
            ->latest('id')->paginate(50);

        return response()->json($alerts);
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $alert = Alert::findOrFail($id);
        if (! $alert->acknowledged_at) {
            $alert->forceFill(['acknowledged_at' => now()])->save();
            $this->activity->log('alert.acknowledged', ['by' => $request->user()?->getKey(), 'type' => $alert->getRawOriginal('type')], $alert);
        }

        return response()->json(['data' => $alert]);
    }

    public function rules(AlertEngine $engine): JsonResponse
    {
        $tenant = (int) TenantContext::current();
        $rows = collect(array_keys(AlertEngine::DEFAULTS))->map(fn ($type) => [
            'type' => $type, 'is_active' => $engine->config($tenant, $type) !== null,
            'config' => $engine->config($tenant, $type) ?? AlertEngine::DEFAULTS[$type],
        ]);

        return response()->json(['data' => $rows->values()]);
    }

    public function updateRule(Request $request, string $type, AlertEngine $engine): JsonResponse
    {
        $tenant = (int) TenantContext::current();
        validator(['type' => $type], ['type' => [Rule::in(array_keys(AlertEngine::DEFAULTS))]])->validate();
        $keys = self::RULE_KEYS[$type] ?? [];
        $data = $request->validate(['is_active' => ['sometimes', 'boolean'], 'config' => ['sometimes', 'array']]
            + collect($keys)->mapWithKeys(fn ($r, $k) => ["config.{$k}" => array_merge(['sometimes'], $r)])->all());

        $rule = AlertRule::firstOrNew(['tenant_id' => $tenant, 'type' => $type], ['config' => [], 'is_active' => true]);
        $before = ['is_active' => (bool) $rule->is_active, 'config' => (array) $rule->config];
        $rule->fill([
            'is_active' => $data['is_active'] ?? $rule->is_active ?? true,
            'config' => array_intersect_key(($data['config'] ?? []) + (array) $rule->config, $keys),
        ])->save();
        $engine->forget($tenant);

        $this->activity->log('alert.rule_changed', ['type' => $type, 'before' => $before, 'after' => ['is_active' => $rule->is_active, 'config' => $rule->config]], $rule);

        return response()->json(['data' => ['type' => $type, 'is_active' => $rule->is_active, 'config' => $engine->config($tenant, $type) ?? AlertEngine::DEFAULTS[$type]]]);
    }
}
