<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AddonGroup extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'addon_groups';

    protected $fillable = [
        'tenant_id',
        'client_uuid',
        'name',
        'min_select',
        'max_select',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasMany<Addon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(Addon::class, 'addon_group_id');
    }
}
