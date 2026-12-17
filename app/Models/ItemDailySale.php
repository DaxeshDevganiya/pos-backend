<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemDailySale extends Model
{
    use BelongsToTenant;

    protected $table = 'item_daily_sales';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'business_date',
        'item_id',
        'variant_id',
        'qty',
        'revenue',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'qty' => 'decimal:3',
            'revenue' => 'decimal:2',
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

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'variant_id');
    }
}
