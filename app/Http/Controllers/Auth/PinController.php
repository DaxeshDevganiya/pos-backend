<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

class PinController extends Controller
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /** Staff to pick from on the device's login screen. */
    public function roster(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();

        $staff = User::query()->where('is_active', true)->whereNotNull('pin_hash')
            ->where('role', '!=', UserRole::Ca)
            ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $device->outlet_id))
            ->orderBy('name')->get(['id', 'name', 'role']);

        return response()->json(['data' => $staff]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer'], 'pin' => ['required', 'string']]);
        /** @var Device $device */
        $device = $request->user();
        $cfg = config('cafe.pin');
        $failKey = "pin:fail:{$device->id}:{$data['user_id']}";
        $lockKey = "pin:lock:{$device->id}:{$data['user_id']}";
        $ctx = ['device_id' => $device->id, 'outlet_id' => $device->outlet_id];

        if ($until = Cache::get($lockKey)) {
            throw new ApiException('pin_locked', 'Too many wrong PINs. Try again later.', 423, ['retry_after' => max(1, $until - time())]);
        }

        $user = User::query()->where('is_active', true)->whereNotNull('pin_hash')
            ->where('role', '!=', UserRole::Ca)
            ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $device->outlet_id))
            ->find($data['user_id']);

        if (! $user || ! Hash::check($data['pin'], $user->pin_hash)) {
            Cache::add($failKey, 0, $cfg['lock_seconds']);
            $fails = (int) Cache::increment($failKey);
            $this->activity->log('auth.pin_failed', ['staff_id' => (int) $data['user_id'], 'attempts' => $fails], null, $ctx);

            if ($fails >= $cfg['max_attempts']) {
                Cache::put($lockKey, time() + $cfg['lock_seconds'], $cfg['lock_seconds']);
                Cache::forget($failKey);
                $this->activity->log('auth.pin_locked', ['staff_id' => (int) $data['user_id']], null, $ctx);
                throw new ApiException('pin_locked', 'Too many wrong PINs. Try again later.', 423, ['retry_after' => $cfg['lock_seconds']]);
            }

            throw new ApiException('pin_invalid', 'Wrong PIN.', 422, ['attempts_left' => $cfg['max_attempts'] - $fails]);
        }

        Cache::forget($failKey);
        $user->tokens()->where('name', "pin:{$device->id}")->delete();
        $user->forceFill(['last_login_at' => now()])->save();
        $this->activity->log('auth.pin_login', ['staff_id' => $user->id], $user, $ctx + ['actor' => $user]);

        return response()->json([
            'token' => $user->createToken("pin:{$device->id}", ['user', "device:{$device->id}"])->plainTextToken,
            'user' => $user->only(['id', 'name', 'role', 'outlet_id']),
            'device_id' => $device->id,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->activity->log('auth.logout', ['staff_id' => $actor->getKey()]);
        $actor->currentAccessToken()->delete();

        return response()->json(['ok' => true]);
    }
}
