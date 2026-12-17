<?php

namespace App\Models;

use App\Enums\SupplierBillStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierBill extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_bills';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'supplier_id',
        'bill_ref',
        'bill_date',
        'due_date',
        'amount',
        'gst_amount',
        'paid_amount',
        'status',
        'photo_path',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'bill_date' => 'date',
            'due_date' => 'date',
            'amount' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'status' => SupplierBillStatus::class,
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

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /** @return HasMany<SupplierPayment, $this> */
    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'supplier_bill_id');
    }
}
