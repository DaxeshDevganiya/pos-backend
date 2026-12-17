<?php

namespace App\Models;

use App\Enums\BillOrderType;
use App\Enums\BillStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\BillFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bill extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BillFactory> */
    use HasFactory;

    protected $table = 'bills';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'client_uuid',
        'device_id',
        'user_id',
        'bill_no',
        'order_type',
        'table_id',
        'customer_id',
        'status',
        'subtotal',
        'discount',
        'discount_reason',
        'tax_total',
        'cgst',
        'sgst',
        'igst',
        'round_off',
        'total',
        'is_gst_bill',
        'print_count',
        'billed_at',
        'business_date',
        'synced_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'order_type' => BillOrderType::class,
            'status' => BillStatus::class,
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'cgst' => 'decimal:2',
            'sgst' => 'decimal:2',
            'igst' => 'decimal:2',
            'round_off' => 'decimal:2',
            'total' => 'decimal:2',
            'is_gst_bill' => 'boolean',
            'billed_at' => 'datetime',
            'business_date' => 'date',
            'synced_at' => 'datetime',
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

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<DiningTable, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** @return HasMany<CustomerLedger, $this> */
    public function customerLedgers(): HasMany
    {
        return $this->hasMany(CustomerLedger::class, 'bill_id');
    }

    /** @return HasMany<LoyaltyLedger, $this> */
    public function loyaltyLedgers(): HasMany
    {
        return $this->hasMany(LoyaltyLedger::class, 'bill_id');
    }

    /** @return HasMany<BillItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class, 'bill_id');
    }

    /** @return HasMany<BillPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(BillPayment::class, 'bill_id');
    }

    /** @return HasMany<BillEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BillEvent::class, 'bill_id');
    }
}
