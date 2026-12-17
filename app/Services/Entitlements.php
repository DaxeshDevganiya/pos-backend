<?php

namespace App\Services;

use App\Enums\FeatureType;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantAddonStatus;
use App\Exceptions\ApiException;
use App\Models\Feature;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\TenantFeatureOverride;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resolution order, first match wins:
 * kill switch -> tenant override -> active add-on -> current plan -> disabled.
 * The result is cached per tenant at `t:{id}:ent`; a global version number invalidates every tenant at once.
 *
 * @phpstan-type FeatureState array{id: int, enabled: bool, limit: int|null, type: string, period: string, source: string}
 * @phpstan-type Resolved array{v: int, tz: string, plan: string, features: array<string, FeatureState>}
 */
class Entitlements
{
    private const VERSION_KEY = 'ent:version';

    /** @return Resolved */
    public function all(Tenant|int $tenant): array
    {
        $id = $tenant instanceof Tenant ? $tenant->id : $tenant;
        $version = (int) Cache::get(self::VERSION_KEY, 1);
        $cached = Cache::get("t:{$id}:ent");

        if (is_array($cached) && ($cached['v'] ?? null) === $version) {
            return $cached;
        }

        [$data, $ttl] = $this->compute($id, $version);
        Cache::put("t:{$id}:ent", $data, $ttl);

        return $data;
    }

    /** Is the feature switched on for this tenant (for limit features: switched on, regardless of usage left). */
    public function allows(Tenant|int $tenant, string $key): bool
    {
        return $this->all($tenant)['features'][$key]['enabled'] ?? false;
    }

    /** null = unlimited (or not a limit feature). */
    public function limit(Tenant|int $tenant, string $key): ?int
    {
        return $this->all($tenant)['features'][$key]['limit'] ?? null;
    }

    public function used(Tenant|int $tenant, string $key): int
    {
        $id = $tenant instanceof Tenant ? $tenant->id : $tenant;

        if ($key === 'staff_users') {
            return User::withoutGlobalScopes()->where('tenant_id', $id)->where('is_active', true)->count();
        }

        $state = $this->all($id)['features'][$key] ?? null;

        if (! $state) {
            return 0;
        }

        return (int) FeatureUsage::withoutGlobalScopes()->where('tenant_id', $id)
            ->where('feature_id', $state['id'])->where('period', $this->period($state['period'], $this->all($id)['tz']))
            ->value('used_count');
    }

    /** Throws 402 unless a limit feature is on and has room for $adding more than $currentUsed. */
    public function assertCapacity(Tenant|int $tenant, string $key, ?int $currentUsed = null, int $adding = 1): void
    {
        $state = $this->all($tenant)['features'][$key] ?? null;

        if (! $state || ! $state['enabled']) {
            throw new ApiException('feature_locked', 'This feature is not part of your plan.', 402, ['feature' => $key]);
        }

        $used = $currentUsed ?? $this->used($tenant, $key);

        if ($state['limit'] !== null && $used + $adding > $state['limit']) {
            throw new ApiException('limit_reached', 'You have reached your plan limit for this feature.', 402,
                ['feature' => $key, 'limit' => $state['limit'], 'used' => $used]);
        }
    }

    /** Atomically count usage of a limit feature in the current period; 402 when it would exceed the limit. */
    public function consume(Tenant|int $tenant, string $key, int $n = 1): void
    {
        $id = $tenant instanceof Tenant ? $tenant->id : $tenant;
        $all = $this->all($id);
        $state = $all['features'][$key] ?? null;

        if (! $state || ! $state['enabled']) {
            throw new ApiException('feature_locked', 'This feature is not part of your plan.', 402, ['feature' => $key]);
        }

        $period = $this->period($state['period'], $all['tz']);

        DB::transaction(function () use ($id, $state, $period, $key, $n) {
            DB::table('feature_usage')->insertOrIgnore([
                'tenant_id' => $id, 'feature_id' => $state['id'], 'period' => $period,
                'used_count' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $row = DB::table('feature_usage')->where('tenant_id', $id)->where('feature_id', $state['id'])
                ->where('period', $period)->lockForUpdate()->first();

            if ($state['limit'] !== null && $row->used_count + $n > $state['limit']) {
                throw new ApiException('limit_reached', 'You have reached your plan limit for this feature.', 402,
                    ['feature' => $key, 'limit' => $state['limit'], 'used' => (int) $row->used_count]);
            }

            DB::table('feature_usage')->where('id', $row->id)->update(['used_count' => $row->used_count + $n, 'updated_at' => now()]);
        });
    }

    public function flush(int $tenantId): void
    {
        Cache::forget("t:{$tenantId}:ent");
    }

    /** Plan, feature or kill-switch change: invalidates every tenant's cache. */
    public function flushAll(): void
    {
        Cache::forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 1) + 1);
    }

    public function period(string $limitPeriod, string $timezone = 'UTC'): string
    {
        $now = now($timezone);

        return match ($limitPeriod) {
            'month' => $now->format('Y-m'),
            'day' => $now->format('Y-m-d'),
            default => 'all',
        };
    }

    /** @return array{0: Resolved, 1: int} data and cache ttl in seconds */
    private function compute(int $id, int $version): array
    {
        $now = now();
        $sub = Subscription::withoutGlobalScopes()->where('tenant_id', $id)->latest('id')->first();
        $plan = $this->effectivePlan($sub, $now);
        $planRows = PlanFeature::where('plan_id', $plan->id)->get()->keyBy('feature_id');
        $overrides = TenantFeatureOverride::withoutGlobalScopes()->where('tenant_id', $id)->get()->keyBy('feature_id');
        $addons = TenantAddon::withoutGlobalScopes()->where('tenant_id', $id)->get()->keyBy('feature_id');
        $next = null;
        $boundary = function (?CarbonInterface $at) use (&$next, $now) {
            if ($at && $at->gt($now) && (! $next || $at->lt($next))) {
                $next = $at;
            }
        };

        $features = [];
        foreach (Feature::all() as $f) {
            $o = $overrides->get($f->id);
            $a = $addons->get($f->id);
            $p = $planRows->get($f->id);
            $overrideLive = $o && ($o->expires_at === null || $o->expires_at->gt($now));
            $addonLive = $a && in_array($a->status, [TenantAddonStatus::Active, TenantAddonStatus::Trial], true)
                && $a->starts_at->lte($now) && ($a->ends_at === null || $a->ends_at->gt($now));

            if ($o) {
                $boundary($o->expires_at);
            }
            if ($a) {
                $boundary($a->starts_at);
                $boundary($a->ends_at);
            }

            [$enabled, $limit, $source] = match (true) {
                ! $f->is_active => [false, null, 'kill_switch'],
                $overrideLive => [(bool) $o->enabled, $o->limit_value, 'override'],
                $addonLive => [true, $a->limit_value, 'addon'],
                $p !== null => [(bool) $p->enabled, $p->limit_value, 'plan'],
                default => [false, null, 'none'],
            };

            $features[$f->key] = [
                'id' => $f->id, 'enabled' => $enabled,
                'limit' => $f->type === FeatureType::Limit ? $limit : null,
                'type' => $f->type->value, 'period' => $f->limit_period->value, 'source' => $source,
            ];
        }

        $ttl = (int) config('cafe.entitlements.cache_ttl', 300);
        if ($next) {
            $ttl = max(1, min($ttl, (int) $now->diffInSeconds($next, true) + 1));
        }

        $data = [
            'v' => $version,
            'tz' => (string) (Tenant::whereKey($id)->value('timezone') ?? 'UTC'),
            'plan' => $plan->code,
            'features' => $features,
        ];

        return [$data, $ttl];
    }

    /** Trial counts as its trial plan; past_due keeps paid features; expired/cancelled fall back to Free. */
    private function effectivePlan(?Subscription $sub, Carbon $now): Plan
    {
        $free = Plan::where('code', 'free')->firstOrFail();

        if (! $sub) {
            return $free;
        }

        $paid = match ($sub->status) {
            SubscriptionStatus::Active, SubscriptionStatus::PastDue => true,
            // The processor flips status at trial end; this only stops a stalled processor granting a trial forever.
            SubscriptionStatus::Trial => $sub->trial_ends_at === null
                || $sub->trial_ends_at->copy()->addDays((int) config('cafe.billing.max_attempts'))->gt($now),
            SubscriptionStatus::Cancelled => $sub->current_period_end?->gt($now) ?? false,
            SubscriptionStatus::Expired => false,
        };

        return $paid ? ($sub->plan ?? $free) : $free;
    }
}
