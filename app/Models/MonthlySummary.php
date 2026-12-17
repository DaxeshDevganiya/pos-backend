<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlySummary extends Model
{
    use BelongsToTenant;

    protected $table = 'monthly_summaries';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'month',
        'net_sales',
        'expenses',
        'expenses_by_cat',
        'est_profit',
        'output_gst',
        'input_gst',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'net_sales' => 'decimal:2',
            'expenses' => 'decimal:2',
            'expenses_by_cat' => 'array',
            'est_profit' => 'decimal:2',
            'output_gst' => 'array',
            'input_gst' => 'decimal:2',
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
