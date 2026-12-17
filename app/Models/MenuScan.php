<?php

namespace App\Models;

use App\Enums\MenuScanSource;
use App\Enums\MenuScanStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuScan extends Model
{
    use BelongsToTenant;

    protected $table = 'menu_scans';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'source',
        'status',
        'image_paths',
        'ocr_confidence',
        'draft',
        'items_created',
        'error',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'source' => MenuScanSource::class,
            'status' => MenuScanStatus::class,
            'image_paths' => 'array',
            'ocr_confidence' => 'decimal:2',
            'draft' => 'array',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
