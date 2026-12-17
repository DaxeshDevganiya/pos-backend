<?php

namespace App\Models;

use App\Enums\BillEventAction;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillEvent extends Model
{
    use BelongsToTenant;

    protected $table = 'bill_events';

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'client_uuid',
        'bill_id',
        'bill_client_uuid',
        'user_id',
        'action',
        'amount',
        'reason',
        'meta',
        'occurred_at',
        'business_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'action' => BillEventAction::class,
            'amount' => 'decimal:2',
            'meta' => 'array',
            'occurred_at' => 'datetime',
            'business_date' => 'date',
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

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
