<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Addon extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'addons';

    protected $fillable = [
        'tenant_id',
        'client_uuid',
        'addon_group_id',
        'name',
        'price',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<AddonGroup, $this> */
    public function addonGroup(): BelongsTo
    {
        return $this->belongsTo(AddonGroup::class, 'addon_group_id');
    }

    /** @return HasMany<BillItemAddon, $this> */
    public function billItemAddons(): HasMany
    {
        return $this->hasMany(BillItemAddon::class, 'addon_id');
    }
}
