<?php

namespace App\Providers;

use App\Contracts\ExpenseAiParser;
use App\Contracts\MenuAiParser;
use App\Contracts\PaymentGateway;
use App\Contracts\SmsSender;
use App\Contracts\WhatsAppProvider;
use App\Enums\FeatureChangeLogEntity;
use App\Models\Feature;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\TenantAddon;
use App\Models\TenantFeatureOverride;
use App\Observers\FeatureChangeLogObserver;
use App\Services\Billing\FakeGateway;
use App\Services\Entitlements;
use App\Services\ExpenseAi\FakeExpenseAiParser;
use App\Services\MenuAi\FakeMenuAiParser;
use App\Services\Sms\LogSmsSender;
use App\Services\WhatsApp\LogWhatsAppProvider;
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
        $this->app->singleton(Entitlements::class);
        $this->app->singleton(PaymentGateway::class, FakeGateway::class);
        $this->app->bind(SmsSender::class, LogSmsSender::class);
        $this->app->bind(MenuAiParser::class, FakeMenuAiParser::class);
        $this->app->bind(WhatsAppProvider::class, LogWhatsAppProvider::class);
        $this->app->bind(ExpenseAiParser::class, FakeExpenseAiParser::class);
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        if ($this->app->isLocal()) {
            Model::shouldBeStrict();
        }

        $this->observeEntitlementSources();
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

    private function observeEntitlementSources(): void
    {
        $watch = [
            [Plan::class, FeatureChangeLogEntity::Plan, true],
            [Feature::class, FeatureChangeLogEntity::Feature, true],
            [PlanFeature::class, FeatureChangeLogEntity::PlanFeature, true],
            [TenantFeatureOverride::class, FeatureChangeLogEntity::Override, false],
            [TenantAddon::class, FeatureChangeLogEntity::Addon, false],
            [Subscription::class, FeatureChangeLogEntity::Subscription, false],
        ];

        foreach ($watch as [$model, $entity, $global]) {
            // observe() only takes class names (resolved through the container), so wire the instance by hand.
            $observer = new FeatureChangeLogObserver($entity, $global);
            $model::created(fn ($m) => $observer->created($m));
            $model::updated(fn ($m) => $observer->updated($m));
            $model::deleted(fn ($m) => $observer->deleted($m));
        }
    }
}
