<?php

namespace App\Models;

use App\Enums\CustomerType;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CustomerFactory> */
    use HasFactory;
    use SoftDeletes;

    protected $table = 'customers';

    protected $fillable = [
        'tenant_id',
        'client_uuid',
        'name',
        'phone',
        'type',
        'gstin',
        'tab_enabled',
        'credit_limit',
        'tab_balance',
        'loyalty_points',
        'visit_count',
        'last_visit_at',
        'whatsapp_opt_in',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'tab_enabled' => 'boolean',
            'credit_limit' => 'decimal:2',
            'tab_balance' => 'decimal:2',
            'last_visit_at' => 'datetime',
            'whatsapp_opt_in' => 'boolean',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return HasMany<CustomerLedger, $this> */
    public function ledgers(): HasMany
    {
        return $this->hasMany(CustomerLedger::class, 'customer_id');
    }

    /** @return HasMany<TabStatement, $this> */
    public function tabStatements(): HasMany
    {
        return $this->hasMany(TabStatement::class, 'customer_id');
    }

    /** @return HasMany<LoyaltyLedger, $this> */
    public function loyaltyLedgers(): HasMany
    {
        return $this->hasMany(LoyaltyLedger::class, 'customer_id');
    }

    /** @return HasMany<Bill, $this> */
    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class, 'customer_id');
    }
}
