<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TabStatement extends Model
{
    use BelongsToTenant;

    protected $table = 'tab_statements';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'period_start',
        'period_end',
        'opening',
        'charges',
        'payments',
        'closing',
        'pdf_path',
        'payment_link',
        'sent_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'opening' => 'decimal:2',
            'charges' => 'decimal:2',
            'payments' => 'decimal:2',
            'closing' => 'decimal:2',
            'sent_at' => 'datetime',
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
}
