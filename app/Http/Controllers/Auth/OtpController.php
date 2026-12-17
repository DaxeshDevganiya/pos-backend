<?php

namespace App\Http\Controllers\Auth;

use App\Contracts\SmsSender;
use App\Enums\SubscriptionBillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OtpController extends Controller
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function send(Request $request, SmsSender $sms): JsonResponse
    {
        $phone = $this->phone($request);
        $cfg = config('cafe.otp');

        $code = ($cfg['fixed_code'] && ! app()->isProduction())
            ? (string) $cfg['fixed_code']
            : str_pad((string) random_int(0, (10 ** $cfg['length']) - 1), $cfg['length'], '0', STR_PAD_LEFT);

        Cache::put($this->key($phone), ['hash' => $this->hash($phone, $code), 'attempts' => 0], $cfg['ttl']);
        $sms->send($phone, "Your Cafe POS code is {$code}. Valid for ".intdiv($cfg['ttl'], 60).' minutes.');

        $this->activity->log('auth.otp_sent', ['phone' => Phone::mask($phone)], null, [
            'tenant_id' => Tenant::where('phone', $phone)->value('id'),
        ]);

        return response()->json(['sent' => true, 'expires_in' => $cfg['ttl']]);
    }

    public function verify(Request $request): JsonResponse
    {
        $phone = $this->phone($request);
        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $cfg = config('cafe.otp');
        $tenant = Tenant::where('phone', $phone)->first();
        $ctx = ['tenant_id' => $tenant?->id];

        $record = Cache::get($this->key($phone));

        if (! $record) {
            $this->activity->log('auth.otp_failed', ['phone' => Phone::mask($phone), 'reason' => 'expired'], null, $ctx);
            throw new ApiException('otp_invalid', 'The code is invalid or expired.', 422);
        }

        if (! hash_equals($record['hash'], $this->hash($phone, (string) $request->input('code')))) {
            $record['attempts']++;
            $burned = $record['attempts'] >= $cfg['max_attempts'];
            $burned ? Cache::forget($this->key($phone)) : Cache::put($this->key($phone), $record, $cfg['ttl']);
            $this->activity->log('auth.otp_failed', ['phone' => Phone::mask($phone), 'attempts' => $record['attempts']], null, $ctx);
            throw new ApiException('otp_invalid', 'The code is invalid or expired.', 422);
        }

        Cache::forget($this->key($phone));
        $isNew = $tenant === null;

        if ($isNew) {
            $data = $request->validate([
                'business_name' => ['required', 'string', 'max:150'],
                'owner_name' => ['required', 'string', 'max:120'],
                'city' => ['nullable', 'string', 'max:80'],
                'gstin' => ['nullable', 'string', 'size:15'],
            ]);
            [$tenant, $owner, $outlet] = $this->signUp($phone, $data);
        } else {
            if ($tenant->status !== TenantStatus::Active) {
                throw new ApiException('tenant_suspended', 'This account is not active.', 403);
            }
            $owner = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('role', UserRole::Owner)->firstOrFail();
            if (! $owner->is_active) {
                throw new ApiException('account_disabled', 'This account is disabled.', 403);
            }
            $outlet = Outlet::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->first();
        }

        $owner->forceFill(['last_login_at' => now()])->save();
        $this->activity->log('auth.otp_verified', ['attempts' => $record['attempts'] + 1], $owner, ['tenant_id' => $tenant->id, 'actor' => $owner]);

        return response()->json([
            'token' => $owner->createToken('otp-session', ['user'])->plainTextToken,
            'is_new' => $isNew,
            'tenant' => $tenant->only(['id', 'name', 'phone', 'city', 'timezone']),
            'outlet' => $outlet?->only(['id', 'name', 'code']),
            'user' => $owner->only(['id', 'name', 'role']),
        ], $isNew ? 201 : 200);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Tenant, 1: User, 2: Outlet}
     */
    private function signUp(string $phone, array $data): array
    {
        return DB::transaction(function () use ($phone, $data) {
            $tenant = Tenant::create([
                'name' => $data['business_name'], 'owner_name' => $data['owner_name'], 'phone' => $phone,
                'city' => $data['city'] ?? null, 'gstin' => $data['gstin'] ?? null,
            ]);
            $outlet = Outlet::create(['tenant_id' => $tenant->id, 'name' => $tenant->name, 'code' => 'A1']);
            $owner = User::create([
                'tenant_id' => $tenant->id, 'outlet_id' => null, 'name' => $data['owner_name'],
                'phone' => $phone, 'role' => UserRole::Owner,
            ]);
            $free = Plan::where('code', 'free')->firstOrFail();
            Subscription::create([
                'tenant_id' => $tenant->id, 'plan_id' => $free->id, 'billing_cycle' => SubscriptionBillingCycle::Monthly,
                'status' => SubscriptionStatus::Active, 'current_period_start' => now(),
            ]);

            $ctx = ['tenant_id' => $tenant->id, 'actor' => $owner];
            $this->activity->log('tenant.created', ['name' => $tenant->name, 'city' => $tenant->city, 'plan' => 'free'], $tenant, $ctx);
            $this->activity->log('outlet.created', ['code' => $outlet->code], $outlet, $ctx + ['outlet_id' => $outlet->id]);

            return [$tenant, $owner, $outlet];
        });
    }

    private function phone(Request $request): string
    {
        $request->merge(['phone' => Phone::normalize((string) $request->input('phone'))]);
        $request->validate(['phone' => ['required', 'regex:/^\d{10}$/']]);

        return $request->input('phone');
    }

    private function key(string $phone): string
    {
        return "otp:{$phone}";
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "{$phone}:{$code}", (string) config('app.key'));
    }
}
