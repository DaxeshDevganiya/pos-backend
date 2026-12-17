<?php

namespace App\Services;

use App\Enums\ActivityLogActorType;
use App\Models\ActivityLog;
use App\Models\AdminUser;
use App\Models\Device;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Writes one activity_logs row per action. Secrets (OTP, PIN, tokens, passwords) are redacted from `data`. */
class ActivityLogger
{
    private const SECRET_KEY = '/pin|otp|token|password|secret|passcode|card_?(no|number)|cvv/i';

    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array{tenant_id?: int|null, outlet_id?: int|null, actor?: Model|null, actor_type?: ActivityLogActorType, actor_id?: int|null, device_id?: int|null, occurred_at?: mixed}  $context
     */
    public function log(string $event, array $data = [], ?Model $entity = null, array $context = []): ActivityLog
    {
        $actor = array_key_exists('actor', $context) ? $context['actor'] : $this->request->user();

        [$type, $actorId] = match (true) {
            isset($context['actor_type']) => [$context['actor_type'], $context['actor_id'] ?? null],
            $actor instanceof Device => [ActivityLogActorType::Device, $actor->getKey()],
            $actor instanceof AdminUser => [ActivityLogActorType::Admin, $actor->getKey()],
            $actor !== null => [ActivityLogActorType::User, $actor->getKey()],
            default => [ActivityLogActorType::System, null],
        };

        $deviceId = $context['device_id'] ?? $this->request->attributes->get('device_id');

        return ActivityLog::create([
            'tenant_id' => array_key_exists('tenant_id', $context) ? $context['tenant_id'] : ($actor?->getAttribute('tenant_id') ?? TenantContext::current()),
            'outlet_id' => $context['outlet_id'] ?? ($entity?->getAttribute('outlet_id')),
            'actor_type' => $type,
            'actor_id' => $actorId,
            'event' => $event,
            'entity' => $entity ? $entity->getTable() : null,
            'entity_id' => $entity?->getKey(),
            'data' => self::redact($data) ?: null,
            'device_id' => $deviceId,
            'ip' => $this->request->ip(),
            'app_version' => $this->request->header('X-App-Version'),
            'occurred_at' => $context['occurred_at'] ?? null,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
