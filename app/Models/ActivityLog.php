<?php

namespace App\Models;

use App\Enums\ActivityLogActorType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    protected $table = 'activity_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'actor_type',
        'actor_id',
        'event',
        'entity',
        'entity_id',
        'data',
        'device_id',
        'ip',
        'app_version',
        'occurred_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'actor_type' => ActivityLogActorType::class,
            'data' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'outlet_id');
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
