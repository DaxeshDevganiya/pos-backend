<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Combo extends Model
{
    use BelongsToTenant;

    protected $table = 'combos';

    protected $fillable = [
        'tenant_id',
        'item_id',
        'component_item_id',
        'component_variant_id',
        'qty',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function componentItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'component_item_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function componentVariant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'component_variant_id');
    }
}
