<?php

namespace App\Support;

use App\Models\Tenant;
use Carbon\CarbonImmutable;

/** "Today" for a cafe is its own calendar day, not the server's (UTC). */
final class TenantClock
{
    public static function timezone(int $tenantId): string
    {
        return (string) (Tenant::whereKey($tenantId)->value('timezone') ?? 'UTC');
    }

    public static function now(int $tenantId): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($tenantId));
    }

    public static function today(int $tenantId): string
    {
        return self::now($tenantId)->toDateString();
    }
}
