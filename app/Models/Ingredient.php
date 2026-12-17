<?php

namespace App\Models;

use App\Enums\IngredientUnit;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ingredient extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'ingredients';

    protected $fillable = [
        'tenant_id',
        'name',
        'unit',
        'cost_per_unit',
        'reorder_level',
        'supplier_id',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'unit' => IngredientUnit::class,
            'cost_per_unit' => 'decimal:4',
            'reorder_level' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /** @return HasMany<RecipeItem, $this> */
    public function recipeItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class, 'ingredient_id');
    }

    /** @return HasMany<OutletStock, $this> */
    public function outletStocks(): HasMany
    {
        return $this->hasMany(OutletStock::class, 'ingredient_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'ingredient_id');
    }
}
