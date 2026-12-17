<?php

namespace App\Models;

use App\Enums\FeatureChangeLogAction;
use App\Enums\FeatureChangeLogEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeatureChangeLog extends Model
{
    protected $table = 'feature_change_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_user_id',
        'tenant_id',
        'entity',
        'entity_id',
        'action',
        'before_json',
        'after_json',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'entity' => FeatureChangeLogEntity::class,
            'action' => FeatureChangeLogAction::class,
            'before_json' => 'array',
            'after_json' => 'array',
        ];
    }

    /** @return BelongsTo<AdminUser, $this> */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'admin_user_id');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
