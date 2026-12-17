<?php

namespace App\Models;

use App\Enums\BillPaymentMode;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillPayment extends Model
{
    use BelongsToTenant;

    protected $table = 'bill_payments';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'bill_id',
        'client_uuid',
        'mode',
        'amount',
        'reference',
        'business_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'mode' => BillPaymentMode::class,
            'amount' => 'decimal:2',
            'business_date' => 'date',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }
}
