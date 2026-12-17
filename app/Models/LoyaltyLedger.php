<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyLedger extends Model
{
    use BelongsToTenant;

    protected $table = 'loyalty_ledger';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'bill_id',
        'rule_id',
        'points',
        'reason',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }

    /** @return BelongsTo<LoyaltyRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(LoyaltyRule::class, 'rule_id');
    }
}
