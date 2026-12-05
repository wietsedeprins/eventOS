<?php

declare(strict_types=1);

namespace EventOS\Shared\Providers;

use EventOS\Modules\Billing\Console\ExpireTrialsCommand;
use EventOS\Modules\Billing\Console\UsageSnapshotCommand;
use EventOS\Modules\Billing\Listeners\StartDefaultSubscription;
use EventOS\Modules\Billing\Saas\EntitlementService;
use EventOS\Modules\Edge\Console\EdgeSimulationSetupCommand;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Events\Policies\EventPolicy;
use EventOS\Modules\Experience\Push\FcmPushGateway;
use EventOS\Modules\Experience\Push\LogPushGateway;
use EventOS\Modules\Experience\Push\PushGateway;
use EventOS\Modules\Identity\Console\GrantPlatformAdminCommand;
use EventOS\Modules\Identity\Console\SyncRolesCommand;
use EventOS\Modules\Operations\Console\HeartbeatCommand;
use EventOS\Modules\Operations\Console\LaunchCheckCommand;
use EventOS\Modules\Payments\Console\FinanceMaintenanceCommand;
use EventOS\Modules\Payments\Console\ReconcileCommand;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Platform\Console\DemoCommand;
use EventOS\Modules\Platform\PlatformSettings;
use EventOS\Modules\Privacy\Console\PrunePersonalDataCommand;
use EventOS\Modules\Tenancy\Events\OrganizationCreated;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Tenancy\Policies\InvitationPolicy;
use EventOS\Modules\Tenancy\Policies\MembershipPolicy;
use EventOS\Modules\Tenancy\Policies\OrganizationPolicy;
use EventOS\Modules\Wallet\Console\SigningKeyCommand;
use EventOS\Modules\Wallet\WalletBinding;
use EventOS\Modules\WhiteLabel\Domains\DnsResolver;
use EventOS\Modules\WhiteLabel\Domains\SystemDnsResolver;
use EventOS\Shared\Saas\Entitlements;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event as EventDispatcher;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

/** Wires all EventOS modules into the Laravel application. */
final class EventOSServiceProvider extends ServiceProvider
{
    private const MODULES = ['Audit', 'Identity', 'Tenancy', 'Events', 'Billing', 'Platform', 'Ledger', 'Wallet', 'Payments', 'Catalog', 'Pos', 'Edge', 'Experience', 'WhiteLabel', 'Operations', 'Privacy'];

    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function register(): void
    {
        // Scoped: reset after every request / queued job (Octane- and worker-safe).
        $this->app->scoped(TenantContext::class);
        $this->app->singleton(PlatformSettings::class);
        $this->app->singleton(PaymentProviderManager::class);
        $this->app->bind(Entitlements::class, EntitlementService::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
        $this->app->singleton(PushGateway::class, fn () => match (config('eventos.push.driver')) {
            'fcm' => new FcmPushGateway((string) config('eventos.push.fcm.project_id'), (string) config('eventos.push.fcm.credentials')),
            default => new LogPushGateway,
        });
    }

    public function boot(): void
    {
        foreach (self::MODULES as $module) {
            $this->loadMigrationsFrom(dirname(__DIR__, 2)."/Modules/{$module}/Database/Migrations");
        }

        if ($this->app->runningInConsole()) {
            $this->commands([SyncRolesCommand::class, GrantPlatformAdminCommand::class, DemoCommand::class, SigningKeyCommand::class, FinanceMaintenanceCommand::class, ReconcileCommand::class, EdgeSimulationSetupCommand::class, ExpireTrialsCommand::class, UsageSnapshotCommand::class, LaunchCheckCommand::class, HeartbeatCommand::class, PrunePersonalDataCommand::class]);
        }

        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(12)->letters()->numbers()->uncompromised()
            : Password::min(12));

        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(Invitation::class, InvitationPolicy::class);
        Gate::policy(Event::class, EventPolicy::class);

        EventDispatcher::listen(OrganizationCreated::class, StartDefaultSubscription::class);

        foreach (['organization', 'member', 'invitation', 'event', 'eventMember', 'user', 'wallet', 'device', 'stage', 'artist', 'performance', 'faq', 'infoPage', 'news', 'pushDevice', 'domain', 'brandedApp'] as $parameter) {
            Route::pattern($parameter, self::UUID_PATTERN);
        }
        Route::bind('wallet', fn (string $value) => WalletBinding::resolve($value));
        Route::pattern('plan', '[a-z0-9_]{1,64}');

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        // Keyed by principal type + id: a visitor and a user can share a numeric id.
        $principal = fn (Request $request): string => $request->user() !== null
            ? class_basename($request->user()).':'.$request->user()->getAuthIdentifier()
            : 'ip:'.$request->ip();

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($principal($request)));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.mb_strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(30)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by('reset:'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(10)->by('reset-ip:'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => Limit::perHour(20)->by('register:'.$request->ip()));
        RateLimiter::for('invitations', fn (Request $request) => Limit::perMinute(20)->by('invitations:'.$request->ip()));
        RateLimiter::for('visitor-refresh', fn (Request $request) => Limit::perMinute(30)->by('visitor-refresh:'.$request->ip()));
        RateLimiter::for('visitor-wallet-write', fn (Request $request) => Limit::perMinute(20)->by('wallet-write:'.$principal($request)));
        RateLimiter::for('payment-webhooks', fn (Request $request) => Limit::perMinute(600)->by('webhooks:'.$request->ip()));
        RateLimiter::for('edge-enroll', fn (Request $request) => Limit::perMinute(10)->by('edge-enroll:'.$request->ip()));
        RateLimiter::for('pos-pin', fn (Request $request) => Limit::perMinute(10)->by('pos-pin:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('edge', fn (Request $request) => Limit::perMinute(1200)->by('edge:'.$request->bearerToken()));
        RateLimiter::for('event-content', fn (Request $request) => Limit::perMinute(120)->by('event-content:'.$request->ip()));
        RateLimiter::for('domain-verify', fn (Request $request) => Limit::perMinute(10)->by('domain-verify:'.$request->user()?->id));
        RateLimiter::for('push-register', fn (Request $request) => Limit::perMinute(20)->by('push-register:'.$request->ip()));
        RateLimiter::for('privacy-export', fn (Request $request) => Limit::perHour(5)->by('privacy:'.$principal($request)));
        RateLimiter::for('create-organization', fn (Request $request) => Limit::perHour(10)->by('org:'.$request->user()?->id));
    }
}
