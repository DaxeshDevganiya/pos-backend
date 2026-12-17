<?php

namespace App\Models;

use App\Enums\FeatureLimitPeriod;
use App\Enums\FeatureType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Feature extends Model
{
    protected $table = 'features';

    protected $fillable = [
        'key',
        'name',
        'description',
        'type',
        'limit_period',
        'is_active',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => FeatureType::class,
            'limit_period' => FeatureLimitPeriod::class,
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<PlanFeature, $this> */
    public function planFeatures(): HasMany
    {
        return $this->hasMany(PlanFeature::class, 'feature_id');
    }

    /** @return HasMany<TenantFeatureOverride, $this> */
    public function tenantFeatureOverrides(): HasMany
    {
        return $this->hasMany(TenantFeatureOverride::class, 'feature_id');
    }

    /** @return HasMany<TenantAddon, $this> */
    public function tenantAddons(): HasMany
    {
        return $this->hasMany(TenantAddon::class, 'feature_id');
    }

    /** @return HasMany<FeatureUsage, $this> */
    public function usages(): HasMany
    {
        return $this->hasMany(FeatureUsage::class, 'feature_id');
    }
}
