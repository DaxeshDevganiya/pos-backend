<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    private const FIELDS = ['id', 'outlet_id', 'name', 'phone', 'role', 'is_active', 'last_login_at'];

    public function __construct(private readonly ActivityLogger $activity, private readonly Entitlements $entitlements) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => User::orderBy('id')->get()->map->only(self::FIELDS)]);
    }

    public function show(User $staff): JsonResponse
    {
        return response()->json(['data' => $staff->only(self::FIELDS)]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = (int) $request->user()->tenant_id;
        $data = $request->validate($this->rules($tenantId, null));
        $this->entitlements->assertCapacity($tenantId, 'staff_users');

        $staff = User::create([
            'tenant_id' => $tenantId, 'outlet_id' => $data['outlet_id'] ?? null, 'name' => $data['name'],
            'phone' => $data['phone'] ?? null, 'role' => $data['role'], 'pin_hash' => Hash::make($data['pin']),
        ]);
        $this->activity->log('staff.created', ['name' => $staff->name, 'role' => $staff->role->value], $staff);

        return response()->json(['data' => $staff->only(self::FIELDS)], 201);
    }

    public function update(Request $request, User $staff): JsonResponse
    {
        $this->guardManageable($staff);
        $data = $request->validate($this->rules((int) $request->user()->tenant_id, $staff));

        if (($data['is_active'] ?? false) && ! $staff->is_active) {
            $this->entitlements->assertCapacity((int) $request->user()->tenant_id, 'staff_users');
        }

        $pin = $data['pin'] ?? null;
        unset($data['pin']);
        $staff->fill($data);
        $pin !== null && $staff->pin_hash = Hash::make($pin);
        $before = $staff->getOriginal();
        $changed = array_keys($staff->getDirty());
        $staff->save();

        if ($pin !== null) {
            $staff->tokens()->delete();
            $this->activity->log('staff.pin_changed', ['by' => $request->user()->getKey()], $staff);
        }
        if (array_key_exists('is_active', $data) && $before['is_active'] && ! $staff->is_active) {
            $staff->tokens()->delete();
            $this->activity->log('staff.deactivated', ['name' => $staff->name, 'role' => $staff->role->value], $staff);
        }
        $this->activity->log('staff.updated', ['name' => $staff->name, 'role' => $staff->role->value, 'fields' => array_values(array_diff($changed, ['pin_hash']))], $staff);

        return response()->json(['data' => $staff->only(self::FIELDS)]);
    }

    public function destroy(User $staff): JsonResponse
    {
        $this->guardManageable($staff);
        $staff->update(['is_active' => false]);
        $staff->tokens()->delete();
        $this->activity->log('staff.deactivated', ['name' => $staff->name, 'role' => $staff->role->value], $staff);

        return response()->json(['ok' => true]);
    }

    private function guardManageable(User $staff): void
    {
        if (in_array($staff->role, [UserRole::Owner, UserRole::Ca], true)) {
            throw new ApiException('forbidden', 'This user cannot be managed here.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function rules(int $tenantId, ?User $staff): array
    {
        $first = $staff ? 'sometimes' : 'required';

        return [
            'name' => [$first, 'string', 'max:120'],
            'phone' => ['nullable', 'regex:/^\d{10}$/', Rule::unique('users', 'phone')->where('tenant_id', $tenantId)->ignore($staff?->id)],
            'role' => [$first, Rule::in([UserRole::Manager->value, UserRole::Cashier->value, UserRole::Kitchen->value])],
            'pin' => [$first, 'digits:'.config('cafe.pin.length')],
            'outlet_id' => ['nullable', 'integer', Rule::exists('outlets', 'id')->where('tenant_id', $tenantId)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
