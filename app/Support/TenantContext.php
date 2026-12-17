<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * The tenant the current request/job is acting for. Registered as a scoped binding (Octane-safe).
 * Resolution: explicit context, else the authenticated user/device's tenant_id, else none.
 */
class TenantContext
{
    private ?int $id = null;

    public static function current(): ?int
    {
        $ctx = app(self::class);

        if ($ctx->id !== null) {
            return $ctx->id;
        }

        // hasUser() never triggers user resolution, so the scope can't recurse while loading the user itself.
        if (Auth::hasUser()) {
            $user = Auth::user();

            return isset($user->tenant_id) ? (int) $user->tenant_id : null;
        }

        return null;
    }

    public static function set(?int $tenantId): void
    {
        app(self::class)->id = $tenantId;
    }

    public static function forget(): void
    {
        self::set(null);
    }

    /** Run a callback as a given tenant (jobs, commands, tests), restoring the previous context after. */
    public static function run(int $tenantId, Closure $callback): mixed
    {
        $ctx = app(self::class);
        $previous = $ctx->id;
        $ctx->id = $tenantId;

        try {
            return $callback();
        } finally {
            $ctx->id = $previous;
        }
    }
}
