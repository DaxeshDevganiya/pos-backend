<?php

namespace App\Models;

use App\Enums\WhatsappMessageStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappMessage extends Model
{
    use BelongsToTenant;

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'tenant_id',
        'to_phone',
        'template',
        'payload',
        'ref_type',
        'ref_id',
        'status',
        'provider_msg_id',
        'attempts',
        'error',
        'cost',
        'sent_at',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => WhatsappMessageStatus::class,
            'cost' => 'decimal:4',
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
