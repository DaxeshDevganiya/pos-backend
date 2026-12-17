<?php

namespace App\Models;

use App\Enums\SyncLogDirection;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncLog extends Model
{
    use BelongsToTenant;

    protected $table = 'sync_logs';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'device_id',
        'direction',
        'records_in',
        'records_ok',
        'records_failed',
        'duration_ms',
        'errors',
        'app_version',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'direction' => SyncLogDirection::class,
            'errors' => 'array',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
