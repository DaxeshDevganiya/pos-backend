<?php

namespace App\Models;

use App\Enums\SupplierPaymentMode;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPayment extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_payments';

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'supplier_bill_id',
        'amount',
        'mode',
        'reference',
        'paid_on',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'mode' => SupplierPaymentMode::class,
            'paid_on' => 'date',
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

    /** @return BelongsTo<SupplierBill, $this> */
    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }
}
