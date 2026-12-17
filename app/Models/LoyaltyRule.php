<?php

namespace App\Models;

use App\Enums\LoyaltyRuleType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyRule extends Model
{
    use BelongsToTenant;

    protected $table = 'loyalty_rules';

    protected $fillable = [
        'tenant_id',
        'type',
        'config',
        'is_active',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => LoyaltyRuleType::class,
            'config' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
