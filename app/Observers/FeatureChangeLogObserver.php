<?php

namespace App\Observers;

use App\Enums\FeatureChangeLogAction;
use App\Enums\FeatureChangeLogEntity;
use App\Models\AdminUser;
use App\Models\FeatureChangeLog;
use App\Services\Entitlements;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Writes feature_change_logs for plans, plan_features, features, overrides, add-ons and subscriptions,
 * and drops the affected entitlement caches. One instance per entity type.
 */
class FeatureChangeLogObserver
{
    public function __construct(private readonly FeatureChangeLogEntity $entity, private readonly bool $global = false) {}

    public function created(Model $m): void
    {
        $this->write($m, FeatureChangeLogAction::Create, null, $m->getAttributes());
    }

    public function updated(Model $m): void
    {
        $changes = array_diff_key($m->getChanges(), ['updated_at' => 1]);

        if ($changes === []) {
            return;
        }

        $this->write($m, FeatureChangeLogAction::Update, array_intersect_key($m->getRawOriginal(), $changes), $changes);
    }

    public function deleted(Model $m): void
    {
        $this->write($m, FeatureChangeLogAction::Delete, $m->getRawOriginal(), null);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function write(Model $m, FeatureChangeLogAction $action, ?array $before, ?array $after): void
    {
        $tenantId = $m->getAttribute('tenant_id');
        // The `admin` guard (super-admin panel) arrives in Phase 11; until then changes have no admin author.
        $admin = config('auth.guards.admin') ? Auth::guard('admin')->user() : null;

        FeatureChangeLog::create([
            'admin_user_id' => $admin instanceof AdminUser ? $admin->getKey() : null,
            'tenant_id' => $this->global ? null : $tenantId,
            'entity' => $this->entity,
            'entity_id' => $m->getKey(),
            'action' => $action,
            'before_json' => $before,
            'after_json' => $after,
        ]);

        $ent = app(Entitlements::class);
        $this->global || ! $tenantId ? $ent->flushAll() : $ent->flush((int) $tenantId);
    }
}
