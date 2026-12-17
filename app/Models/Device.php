<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;

class Device extends Model
{
    use BelongsToTenant;

    use HasApiTokens;
    /** @use HasFactory<DeviceFactory> */
    use HasFactory;

    protected $table = 'devices';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'device_code',
        'device_uuid',
        'model',
        'app_version',
        'fcm_token',
        'last_sync_at',
        'is_active',
    ];

    protected $hidden = ['fcm_token'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'last_sync_at' => 'datetime',
            'is_active' => 'boolean',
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
}
