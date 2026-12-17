<?php

namespace App\Http\Controllers;

use App\Enums\SubscriptionBillingCycle;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subs) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($this->subs->current($this->tenant($request)))]);
    }

    public function trial(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $sub = $this->subs->startTrial($this->tenant($request), $this->plan($data['plan']), $this->cycle($data));

        return response()->json(['data' => $this->present($sub)], 201);
    }

    public function autopay(Request $request): JsonResponse
    {
        if ($request->boolean('revoke')) {
            return response()->json(['data' => $this->present($this->subs->revokeAutopay($this->tenant($request)))]);
        }

        $data = $request->validate($this->rules());
        $sub = $this->subs->setupAutopay($this->tenant($request), $this->plan($data['plan']), $this->cycle($data));

        return response()->json(['data' => $this->present($sub)]);
    }

    public function cancel(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($this->subs->cancel($this->tenant($request)))]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'plan' => ['required', Rule::exists('plans', 'code')->where('is_active', 1)],
            'billing_cycle' => ['nullable', Rule::in(array_column(SubscriptionBillingCycle::cases(), 'value'))],
        ];
    }

    private function tenant(Request $request): Tenant
    {
        return Tenant::findOrFail($request->user()->tenant_id);
    }

    private function plan(string $code): Plan
    {
        return Plan::where('code', $code)->firstOrFail();
    }

    /** @param array<string, mixed> $data */
    private function cycle(array $data): SubscriptionBillingCycle
    {
        return SubscriptionBillingCycle::from($data['billing_cycle'] ?? 'monthly');
    }

    /** @return array<string, mixed> */
    private function present(Subscription $s): array
    {
        $s->loadMissing('plan');

        return [
            'plan' => $s->plan?->code, 'status' => $s->status->value, 'billing_cycle' => $s->billing_cycle->value,
            'trial_ends_at' => $s->trial_ends_at, 'current_period_end' => $s->current_period_end,
            'trial_days_left' => $s->trial_ends_at && $s->status->value === 'trial' ? max(0, (int) now()->diffInDays($s->trial_ends_at, false)) : null,
            'autopay_status' => $s->autopay_status->value, 'cancelled_at' => $s->cancelled_at,
        ];
    }
}
