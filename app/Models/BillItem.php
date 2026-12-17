<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillItem extends Model
{
    use BelongsToTenant;

    protected $table = 'bill_items';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'bill_id',
        'client_uuid',
        'item_id',
        'variant_id',
        'name_snapshot',
        'qty',
        'unit_price',
        'discount',
        'tax_rate',
        'tax_amount',
        'line_total',
        'kot_no',
        'note',
        'business_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'business_date' => 'date',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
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

    /** @return HasMany<BillItemAddon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(BillItemAddon::class, 'bill_item_id');
    }
}
