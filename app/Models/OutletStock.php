<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutletStock extends Model
{
    use BelongsToTenant;

    protected $table = 'outlet_stock';

    public const CREATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'ingredient_id',
        'qty_on_hand',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'qty_on_hand' => 'decimal:3',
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

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class, 'ingredient_id');
    }
}
