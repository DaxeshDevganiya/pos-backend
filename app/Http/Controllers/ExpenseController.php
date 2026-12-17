<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Http\Controllers\Menu\MenuResourceController;
use App\Jobs\UpdateDailySummaries;
use App\Models\CashDay;
use App\Models\Expense;
use App\Models\User;
use App\Services\SupplierDues;
use App\Support\TenantClock;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Expenses from the owner/manager app (the phone also pushes them through sync).
 * Same-day edits by anyone allowed to write; past days or a closed day: owner only.
 */
class ExpenseController extends MenuResourceController
{
    protected string $model = Expense::class;

    protected string $entity = 'expense';

    protected ?string $eventPrefix = 'expense';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';
        $tenant = TenantContext::current();
        if ($request->input('mode') === 'credit' && ! $this->entitlements->allows((int) $tenant, 'supplier_dues')) {
            throw new ApiException('feature_locked', 'Credit expenses need supplier dues.', 402, ['feature' => 'supplier_dues']);
        }

        return [
            'category_id' => [$req, 'integer', Rule::exists('expense_categories', 'id')->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant))],
            'supplier_id' => ['nullable', 'integer', $this->owned('suppliers'), Rule::requiredIf(fn () => $request->input('mode') === 'credit')],
            'amount' => [$req, 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'mode' => ['sometimes', Rule::in(['cash', 'upi', 'card', 'bank', 'credit'])],
            'note' => ['nullable', 'string', 'max:255'],
            'source' => ['sometimes', Rule::in(['manual', 'voice', 'photo'])],
            'gst_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'business_date' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.TenantClock::now((int) $tenant)->addDay()->toDateString()],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $request->filled('from') && $query->where('business_date', '>=', $request->input('from'));
        $request->filled('to') && $query->where('business_date', '<=', $request->input('to'));
        $request->filled('category_id') && $query->where('category_id', (int) $request->input('category_id'));
        $query->limit(1000);
    }

    protected function persist(Model $model, array $data): Model
    {
        $tenant = (int) TenantContext::current();
        $oldDate = $model->exists ? $model->getAttribute('business_date')->toDateString() : null;
        $oldDate && $this->guardDay($oldDate);

        if (($data['mode'] ?? $model->getAttribute('mode')?->value) === 'credit' && ! $this->entitlements->allows($tenant, 'supplier_dues')) {
            throw new ApiException('feature_locked', 'Credit expenses need supplier dues.', 402, ['feature' => 'supplier_dues']);
        }

        if (! $model->exists) {
            $data += ['business_date' => TenantClock::today($tenant), 'mode' => 'cash', 'source' => 'manual'];
            $model->setAttribute('outlet_id', $this->outletId($this->request));
            $model->setAttribute('user_id', $this->request->user()?->getKey());
        }
        $this->guardDay($data['business_date'] ?? $oldDate);

        parent::persist($model, Arr::except($data, []));
        /** @var Expense $model */
        app(SupplierDues::class)->fromExpense($model);
        $this->refreshDays($model, $oldDate);

        return $model;
    }

    protected function guardDelete(Model $model): void
    {
        $this->guardDay($model->getAttribute('business_date')->toDateString());
    }

    protected function remove(Model $model): void
    {
        $model->delete();
        $this->refreshDays($model, null);
    }

    protected function summary(Model $model): array
    {
        return Arr::only($model->getAttributes(), ['amount', 'category_id', 'mode', 'source', 'business_date']);
    }

    /** Past days and closed days are the owner's to change. */
    private function guardDay(string $date): void
    {
        $user = $this->request->user();
        $isOwner = $user instanceof User && $user->role === UserRole::Owner;
        $closed = CashDay::where('outlet_id', $this->outletId($this->request))->where('business_date', $date)->whereNotNull('closed_at')->exists();

        if (! $isOwner && ($closed || $date < TenantClock::today((int) TenantContext::current()))) {
            throw new ApiException('day_locked', 'Only the owner can change expenses of a past or closed day.', 403);
        }
    }

    private function refreshDays(Model $model, ?string $oldDate): void
    {
        $dates = array_values(array_unique(array_filter([$model->getAttribute('business_date')->toDateString(), $oldDate])));
        DB::afterCommit(fn () => UpdateDailySummaries::dispatch((int) $model->getAttribute('tenant_id'), (int) $model->getAttribute('outlet_id'), $dates));
    }
}
