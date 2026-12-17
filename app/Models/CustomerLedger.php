<?php

namespace App\Models;

use App\Enums\CustomerLedgerMode;
use App\Enums\CustomerLedgerType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerLedger extends Model
{
    use BelongsToTenant;

    protected $table = 'customer_ledger';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'bill_id',
        'type',
        'amount',
        'mode',
        'reference',
        'entry_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => CustomerLedgerType::class,
            'amount' => 'decimal:2',
            'mode' => CustomerLedgerMode::class,
            'entry_date' => 'date',
        ];
    }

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
}
