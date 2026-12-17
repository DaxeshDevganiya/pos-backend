<?php

namespace App\Models;

use App\Enums\CaExportFormat;
use App\Enums\CaExportStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaExport extends Model
{
    use BelongsToTenant;

    protected $table = 'ca_exports';

    protected $fillable = [
        'tenant_id',
        'period_start',
        'period_end',
        'format',
        'file_path',
        'status',
        'requested_by',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'format' => CaExportFormat::class,
            'status' => CaExportStatus::class,
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
