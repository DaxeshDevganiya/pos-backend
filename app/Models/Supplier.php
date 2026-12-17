<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'suppliers';

    protected $fillable = [
        'tenant_id',
        'name',
        'phone',
        'gstin',
        'payment_terms_days',
        'balance_due',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'balance_due' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasMany<Ingredient, $this> */
    public function ingredients(): HasMany
    {
        return $this->hasMany(Ingredient::class, 'supplier_id');
    }

    /** @return HasMany<Expens, $this> */
    public function expenss(): HasMany
    {
        return $this->hasMany(Expens::class, 'supplier_id');
    }

    /** @return HasMany<SupplierBill, $this> */
    public function bills(): HasMany
    {
        return $this->hasMany(SupplierBill::class, 'supplier_id');
    }

    /** @return HasMany<SupplierPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'supplier_id');
    }
}
