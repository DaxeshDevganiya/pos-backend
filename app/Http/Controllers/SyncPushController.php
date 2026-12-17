<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Device;
use App\Services\Sync\SyncPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncPushController extends Controller
{
    public function __invoke(Request $request, SyncPushService $sync): JsonResponse
    {
        $deviceId = $request->attributes->get('device_id');
        if (! $deviceId) {
            throw new ApiException('device_required', 'Sync must come from a registered device.', 403);
        }

        $request->validate([
            'bills' => ['sometimes', 'array', 'max:50'],
            'bill_events' => ['sometimes', 'array', 'max:50'],
            'expenses' => ['sometimes', 'array', 'max:50'],
            'cash_days' => ['sometimes', 'array', 'max:50'],
        ]);

        $device = Device::findOrFail($deviceId);

        return response()->json($sync->push($device, $request->only(['bills', 'bill_events', 'expenses', 'cash_days']), $request->header('X-App-Version'), $request->ip()));
    }
}
