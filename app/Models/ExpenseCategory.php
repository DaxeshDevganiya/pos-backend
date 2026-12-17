<?php

namespace App\Models;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseCategory extends Model
{
    protected $table = 'expense_categories';

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    protected static function booted(): void
    {
        static::addGlobalScope('tenant_or_system', function (Builder $q) {
            $id = TenantContext::current();
            if ($id !== null) {
                $q->where(fn ($w) => $w->where('expense_categories.tenant_id', $id)->orWhereNull('expense_categories.tenant_id'));
            }
        });
    }
}
