<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ItemFactory> */
    use HasFactory;
    use SoftDeletes;

    protected $table = 'items';

    protected $fillable = [
        'tenant_id',
        'client_uuid',
        'category_id',
        'name',
        'short_code',
        'price',
        'tax_rate_id',
        'hsn_sac',
        'is_veg',
        'has_variants',
        'track_stock',
        'is_active',
        'sort',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_veg' => 'boolean',
            'has_variants' => 'boolean',
            'track_stock' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** @return BelongsTo<TaxRate, $this> */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    /** @return HasMany<OutletItemPrice, $this> */
    public function outletItemPrices(): HasMany
    {
        return $this->hasMany(OutletItemPrice::class, 'item_id');
    }

    /** @return HasMany<ItemVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ItemVariant::class, 'item_id');
    }

    /** @return HasMany<Combo, $this> */
    public function combos(): HasMany
    {
        return $this->hasMany(Combo::class, 'item_id');
    }

    /** @return HasMany<BillItem, $this> */
    public function billItems(): HasMany
    {
        return $this->hasMany(BillItem::class, 'item_id');
    }

    /** @return HasMany<RecipeItem, $this> */
    public function recipeItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class, 'item_id');
    }

    /** @return HasMany<ItemDailySale, $this> */
    public function dailySales(): HasMany
    {
        return $this->hasMany(ItemDailySale::class, 'item_id');
    }

    /** @return BelongsToMany<AddonGroup, $this> */
    public function addonGroups(): BelongsToMany
    {
        return $this->belongsToMany(AddonGroup::class, 'item_addon_groups', 'item_id', 'addon_group_id');
    }
}
