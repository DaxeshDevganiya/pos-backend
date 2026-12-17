<?php

namespace App\Models;

use App\Enums\ExpensMode;
use App\Enums\ExpensSource;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expens extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'expenses';

    protected $fillable = [
        'tenant_id',
        'outlet_id',
        'client_uuid',
        'user_id',
        'category_id',
        'supplier_id',
        'amount',
        'mode',
        'note',
        'source',
        'photo_path',
        'gst_amount',
        'business_date',
    ];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'mode' => ExpensMode::class,
            'source' => ExpensSource::class,
            'gst_amount' => 'decimal:2',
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

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
