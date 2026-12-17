<?php

namespace App\Providers;

use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        if ($this->app->isLocal()) {
            Model::shouldBeStrict();
        }

        $this->configureRateLimiters();
    }

    private function configureRateLimiters(): void
    {
        $tenantKey = fn (Request $r) => 'tenant:'.($r->user()?->getAttribute('tenant_id') ?? $r->ip());

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($tenantKey($r)));
        RateLimiter::for('sync', fn (Request $r) => Limit::perMinute(30)->by($tenantKey($r)));
        RateLimiter::for('otp-verify', fn (Request $r) => Limit::perMinute(10)->by('phone:'.($r->input('phone') ?? $r->ip())));
        RateLimiter::for('otp', fn (Request $r) => Limit::perMinute(5)->by('phone:'.($r->input('phone') ?? $r->ip())));
    }
}
