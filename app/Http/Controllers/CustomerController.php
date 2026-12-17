<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Controllers\Menu\MenuResourceController;
use App\Models\Customer;
use App\Services\LoyaltyService;
use App\Support\Money;
use App\Support\Phone;
use App\Support\TenantClock;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Customers for all plans; tab fields need `monthly_tabs`, loyalty endpoints need `loyalty` (route middleware). */
class CustomerController extends MenuResourceController
{
    protected string $model = Customer::class;

    protected string $entity = 'customer';

    protected ?string $eventPrefix = 'customer';

    protected function rules(Request $request, ?Model $model): array
    {
        $request->filled('phone') && $request->merge(['phone' => Phone::normalize((string) $request->input('phone'))]);

        return [
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => [$model ? 'sometimes' : 'required', 'regex:/^\d{10}$/', Rule::unique('customers', 'phone')
                ->where('tenant_id', TenantContext::current())->whereNull('deleted_at')->ignore($model?->getKey())],
            'type' => ['sometimes', Rule::in(['walk_in', 'regular', 'office', 'hostel', 'other'])],
            'gstin' => ['nullable', 'string', 'size:15'],
            'whatsapp_opt_in' => ['sometimes', 'boolean'],
            'tab_enabled' => ['sometimes', 'boolean'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        if ($q = $request->string('q')->trim()->value()) {
            $query->where(fn ($w) => $w->where('phone', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%"));
        }
        $request->boolean('tab') && $query->where('tab_enabled', true);
        $query->limit(500);
    }

    protected function persist(Model $model, array $data): Model
    {
        $tabFields = array_intersect_key($data, ['tab_enabled' => 1, 'credit_limit' => 1]);
        if ($tabFields && ! $this->entitlements->allows((int) TenantContext::current(), 'monthly_tabs')) {
            throw new ApiException('feature_locked', 'This feature is not part of your plan.', 402, ['feature' => 'monthly_tabs']);
        }

        $wasTab = (bool) $model->getAttribute('tab_enabled');
        $oldLimit = $model->getAttribute('credit_limit');
        parent::persist($model, $data);

        if (! $wasTab && (bool) ($data['tab_enabled'] ?? false)) {
            $this->activity->log('tab.enabled', ['limit' => $model->getAttribute('credit_limit')], $model);
        }
        if (array_key_exists('credit_limit', $data) && (string) $oldLimit !== (string) $model->getAttribute('credit_limit')) {
            $this->activity->log('tab.limit_set', ['limit' => $model->getAttribute('credit_limit')], $model);
        }

        return $model;
    }

    protected function summary(Model $model): array
    {
        return ['name' => $model->getAttribute('name'), 'phone' => Phone::mask((string) $model->getAttribute('phone'))];
    }

    public function ledger(string $id): JsonResponse
    {
        $customer = $this->find($id);
        $rows = DB::table('customer_ledger')->where('tenant_id', TenantContext::current())->where('customer_id', $customer->getKey())
            ->orderByDesc('entry_date')->orderByDesc('id')->limit(500)->get();

        return response()->json(['data' => ['balance' => $customer->getAttribute('tab_balance'), 'credit_limit' => $customer->getAttribute('credit_limit'), 'entries' => $rows]]);
    }

    /** Customer settles (part of) their tab. */
    public function tabPayment(Request $request, string $id): JsonResponse
    {
        $customer = $this->find($id);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'mode' => ['required', Rule::in(['cash', 'upi', 'card', 'bank', 'other'])],
            'reference' => ['nullable', 'string', 'max:120'],
            'entry_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $tenantId = (int) TenantContext::current();

        DB::transaction(function () use ($customer, $data, $tenantId) {
            DB::table('customer_ledger')->insert([
                'tenant_id' => $tenantId, 'customer_id' => $customer->getKey(), 'type' => 'payment',
                'amount' => Money::from((string) $data['amount'])->negate()->toDecimal(), 'mode' => $data['mode'],
                'reference' => $data['reference'] ?? null, 'entry_date' => $data['entry_date'] ?? TenantClock::today($tenantId),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $balance = (string) DB::table('customer_ledger')->where('tenant_id', $tenantId)->where('customer_id', $customer->getKey())->sum('amount');
            $customer->forceFill(['tab_balance' => Money::from($balance)->toDecimal()])->save();
        });

        $this->activity->log('tab.payment_recorded', ['amount' => Money::from((string) $data['amount'])->toDecimal(), 'mode' => $data['mode']], $customer);

        return response()->json(['data' => ['balance' => $customer->refresh()->getAttribute('tab_balance')]], 201);
    }

    public function loyalty(string $id): JsonResponse
    {
        $customer = $this->find($id);
        $rows = DB::table('loyalty_ledger')->where('tenant_id', TenantContext::current())->where('customer_id', $customer->getKey())
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => ['points' => $customer->getAttribute('loyalty_points'), 'visits' => $customer->getAttribute('visit_count'), 'entries' => $rows]]);
    }

    public function redeem(Request $request, string $id, LoyaltyService $loyalty): JsonResponse
    {
        $customer = $this->find($id);
        $data = $request->validate(['points' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:120']]);

        $balance = $loyalty->redeem((int) TenantContext::current(), (int) $customer->getKey(), (int) $data['points'], $data['reason'] ?? null);

        return response()->json(['data' => ['points' => $balance]]);
    }
}
