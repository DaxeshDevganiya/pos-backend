<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Exceptions\ApiException;
use App\Jobs\UpdateDailySummaries;
use App\Models\CashDay;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\AlertEngine;
use App\Services\AlertService;
use App\Support\Money;
use App\Support\TenantClock;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Day open / close / reopen for the outlet's cash drawer. */
class CashDayController extends Controller
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function show(Request $request, string $date): JsonResponse
    {
        validator(['date' => $date], ['date' => 'date_format:Y-m-d'])->validate();
        $day = CashDay::where('outlet_id', $this->outlet($request))->whereDate('business_date', $date)->first();

        return response()->json(['data' => $day]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['nullable', 'date_format:Y-m-d'],
            'opening_cash' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ]);
        [$tenant, $outlet, $date] = $this->context($request, $data['business_date'] ?? null);

        if (CashDay::where('outlet_id', $outlet)->whereDate('business_date', $date)->exists()) {
            throw new ApiException('day_already_open', 'This day is already open.', 409);
        }
        $opening = $data['opening_cash'] ?? CashDay::where('outlet_id', $outlet)->whereDate('business_date', '<', $date)
            ->whereNotNull('counted_cash')->orderByDesc('business_date')->value('counted_cash') ?? 0;

        $day = CashDay::create([
            'tenant_id' => $tenant, 'outlet_id' => $outlet, 'client_uuid' => (string) Str::uuid(),
            'business_date' => $date, 'opening_cash' => Money::from($opening)->toDecimal(),
        ]);
        (new UpdateDailySummaries($tenant, $outlet, [$date]))->handle();
        $this->activity->log('day.opened', ['business_date' => $date, 'opening_cash' => $day->fresh()?->opening_cash], $day, ['outlet_id' => $outlet]);

        return response()->json(['data' => $day->fresh()], 201);
    }

    public function close(Request $request, AlertService $alerts): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['nullable', 'date_format:Y-m-d'],
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ]);
        [$tenant, $outlet, $date] = $this->context($request, $data['business_date'] ?? null);

        $day = CashDay::where('outlet_id', $outlet)->whereDate('business_date', $date)->first()
            ?? CashDay::create(['tenant_id' => $tenant, 'outlet_id' => $outlet, 'client_uuid' => (string) Str::uuid(), 'business_date' => $date]);
        if ($day->closed_at) {
            throw new ApiException('day_closed', 'This day is already closed.', 409);
        }

        $day->update(['counted_cash' => Money::from($data['counted_cash'])->toDecimal(), 'closed_by' => $request->user()?->getKey(), 'closed_at' => now()]);
        (new UpdateDailySummaries($tenant, $outlet, [$date]))->handle();
        $day->refresh();

        $short = Money::from((string) $day->expected_cash)->sub(Money::from((string) $day->counted_cash));
        $rule = app(AlertEngine::class)->config($tenant, 'cash_mismatch');
        if ($rule !== null && $short->paise() > (int) round((float) ($rule['short_amount'] ?? config('cafe.day_close.short_alert', 100)) * 100)) {
            $alerts->raise($tenant, AlertType::CashMismatch, "Cash short by ₹{$short->toDecimal()} on {$date}.", AlertSeverity::Warning,
                ['expected' => (string) $day->expected_cash, 'counted' => (string) $day->counted_cash], 'cash_days', $day->id, $outlet, null, $date);
        }
        $this->activity->log('day.closed', ['business_date' => $date, 'expected' => (string) $day->expected_cash, 'counted' => (string) $day->counted_cash, 'difference' => (string) $day->difference], $day, ['outlet_id' => $outlet]);

        return response()->json(['data' => $day]);
    }

    public function reopen(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);
        [, $outlet, $date] = $this->context($request, $data['business_date']);
        $day = CashDay::where('outlet_id', $outlet)->whereDate('business_date', $date)->whereNotNull('closed_at')->firstOrFail();

        $day->update(['closed_at' => null, 'closed_by' => null]);
        $this->activity->log('day.reopened', ['business_date' => $date, 'reason' => $data['reason']], $day, ['outlet_id' => $outlet]);

        return response()->json(['data' => $day->fresh()]);
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function context(Request $request, ?string $date): array
    {
        $tenant = (int) TenantContext::current();

        return [$tenant, $this->outlet($request), $date ?? TenantClock::today($tenant)];
    }

    private function outlet(Request $request): int
    {
        return (int) ($request->attributes->get('outlet_id') ?? $request->input('outlet_id') ?? Outlet::query()->orderBy('id')->value('id'));
    }
}
