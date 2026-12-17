<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailySummary extends Model
{
    use BelongsToTenant;

    protected $table = 'daily_summaries';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'business_date',
        'bills_count',
        'gross_sales',
        'discounts',
        'tax_total',
        'net_sales',
        'cash_sales',
        'upi_sales',
        'card_sales',
        'tab_sales',
        'expenses',
        'est_profit',
        'cancelled_count',
        'cancelled_value',
        'avg_bill_value',
        'hourly_sales',
        'top_items',
        'recalculated_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'gross_sales' => 'decimal:2',
            'discounts' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'net_sales' => 'decimal:2',
            'cash_sales' => 'decimal:2',
            'upi_sales' => 'decimal:2',
            'card_sales' => 'decimal:2',
            'tab_sales' => 'decimal:2',
            'expenses' => 'decimal:2',
            'est_profit' => 'decimal:2',
            'cancelled_value' => 'decimal:2',
            'avg_bill_value' => 'decimal:2',
            'hourly_sales' => 'array',
            'top_items' => 'array',
            'recalculated_at' => 'datetime',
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
}
