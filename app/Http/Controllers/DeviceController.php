<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Device;
use App\Models\Outlet;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Device::orderBy('id')->get(['id', 'outlet_id', 'device_code', 'model', 'app_version', 'last_sync_at', 'is_active'])]);
    }

    public function register(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $data = $request->validate([
            'device_uuid' => ['required', 'uuid'],
            'model' => ['nullable', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:20'],
            'fcm_token' => ['nullable', 'string', 'max:255'],
            'outlet_id' => ['nullable', 'integer', Rule::exists('outlets', 'id')->where('tenant_id', $tenantId)->where('is_active', 1)],
        ]);

        $device = DB::transaction(function () use ($data, $tenantId) {
            $existing = Device::withoutGlobalScopes()->where('device_uuid', $data['device_uuid'])->lockForUpdate()->first();

            if ($existing && $existing->tenant_id !== $tenantId) {
                throw new ApiException('device_conflict', 'This device belongs to another account.', 409);
            }

            $attrs = array_filter(['model' => $data['model'] ?? null, 'app_version' => $data['app_version'] ?? null, 'fcm_token' => $data['fcm_token'] ?? null], fn ($v) => $v !== null);

            if ($existing) {
                $existing->fill($attrs + ['is_active' => true])->save();
                $existing->tokens()->delete();

                return $existing;
            }

            $outletId = $data['outlet_id'] ?? Outlet::where('is_active', true)->orderBy('id')->value('id');
            $next = (int) Device::query()->selectRaw('max(cast(substr(device_code, 2) as unsigned)) as m')->value('m') + 1;

            return Device::create($attrs + [
                'tenant_id' => $tenantId, 'outlet_id' => $outletId,
                'device_code' => 'D'.$next, 'device_uuid' => $data['device_uuid'],
            ]);
        });

        $this->activity->log('device.registered', ['model' => $device->model, 'app_version' => $device->app_version], $device, ['device_id' => $device->id, 'outlet_id' => $device->outlet_id]);

        return response()->json([
            'token' => $device->createToken('device', ['device', "device:{$device->id}"])->plainTextToken,
            'device' => $device->only(['id', 'outlet_id', 'device_code']),
        ], 201);
    }

    public function revoke(Device $device): JsonResponse
    {
        $device->update(['is_active' => false]);
        $device->tokens()->delete();
        // Staff sessions started on this device carry its id in their token abilities.
        DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())
            ->where('name', "pin:{$device->id}")->delete();

        $this->activity->log('device.revoked', ['model' => $device->model, 'app_version' => $device->app_version], $device, ['device_id' => $device->id, 'outlet_id' => $device->outlet_id]);

        return response()->json(['ok' => true]);
    }
}
