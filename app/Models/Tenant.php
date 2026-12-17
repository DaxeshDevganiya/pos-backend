<?php

namespace App\Models;

use App\Enums\TenantLanguage;
use App\Enums\TenantStatus;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'tenants';

    protected $fillable = [
        'name',
        'owner_name',
        'phone',
        'email',
        'gstin',
        'city',
        'state',
        'timezone',
        'language',
        'status',
        'referred_by',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'language' => TenantLanguage::class,
            'status' => TenantStatus::class,
        ];
    }

    /** @return HasMany<Outlet, $this> */
    public function outlets(): HasMany
    {
        return $this->hasMany(Outlet::class, 'tenant_id');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'tenant_id');
    }

    /** @return HasMany<Device, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class, 'tenant_id');
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'tenant_id');
    }
}
