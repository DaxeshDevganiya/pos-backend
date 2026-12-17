<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    use BelongsToTenant;

    protected $table = 'alerts';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'type',
        'severity',
        'user_id',
        'ref_type',
        'ref_id',
        'message',
        'data',
        'sent_whatsapp',
        'acknowledged_at',
        'business_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'severity' => AlertSeverity::class,
            'data' => 'array',
            'sent_whatsapp' => 'boolean',
            'acknowledged_at' => 'datetime',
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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
