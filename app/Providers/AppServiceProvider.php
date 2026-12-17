<?php

namespace App\Providers;

use App\Core\Ai\AiGatewayManager;
use App\Core\Alerts\Observers\PlatformAlertObserver;
use App\Core\Alerts\PlatformAlert;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\BillingManager;
use App\Core\Billing\Contracts\BillingProvider;
use App\Core\Billing\PaymentGatewayManager;
use App\Core\Billing\PaymentRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Realtime\Adapters\NullRealtimePublisher;
use App\Core\Realtime\Adapters\SseRealtimePublisher;
use App\Core\Realtime\Contracts\RealtimePublisher;
use App\Core\Realtime\Contracts\StreamTransport;
use App\Core\Realtime\Transports\PollingTransport;
use App\Core\Realtime\Transports\PubSubTransport;
use App\Platform\Models\PlatformUser;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // MF-5 : individual access exceptions read once per request (reset per request / queued job).
        $this->app->scoped(\App\Company\RBAC\AdjustedPermissionKeys::class);

        // ADR-830 : unnamed `throttle:N,M` limits its own route. Bound in the container (not as an alias) so the
        // middleware keeps its priority slot and `withoutMiddleware(ThrottleRequests::class)` still disables it.
        $this->app->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\RouteScopedThrottleRequests::class);

        $this->app->singleton(BillingManager::class);
        $this->app->scoped(\App\Core\Jobdomains\JobdomainCapabilities::class); // MF-4 : declared capabilities memoised per request

        $this->app->bind(BillingProvider::class, function ($app) {
            return $app->make(BillingManager::class)->driver();
        });

        $this->app->singleton(PaymentGatewayManager::class);

        // W-SIGNATURE-1 (ADR-651): Signature Provider Manager singleton (extensions prestataires).
        $this->app->singleton(\App\Modules\Workforce\Signature\Providers\SignatureProviderManager::class);

        // ADR-411: AI Gateway Manager singleton
        $this->app->singleton(AiGatewayManager::class);

        // ADR-523: DSN Gateway Manager singleton
        $this->app->singleton(\App\Core\Workforce\Dsn\Gateway\DsnGatewayManager::class);

        $this->app->bind(\App\Core\Workforce\Dsn\Gateway\DsnGatewayInterface::class, function ($app) {
            return $app->make(\App\Core\Workforce\Dsn\Gateway\DsnGatewayManager::class)->driver();
        });

        // ADR-534: Bind NE HTTP client (real) — DsnGatewayManager resolves this when driver=net-entreprises
        $this->app->bind(
            \App\Core\Workforce\Dsn\Gateway\NetEntreprises\NetEntreprisesClientInterface::class,
            \App\Core\Workforce\Dsn\Gateway\NetEntreprises\NetEntreprisesHttpClient::class,
        );

        // ADR-125: Bind realtime publisher (sse or null)
        $this->app->singleton(RealtimePublisher::class, function () {
            return match (config('realtime.driver')) {
                'sse' => new SseRealtimePublisher,
                default => new NullRealtimePublisher,
            };
        });

        // ADR-128: Bind stream transport based on config
        $this->app->singleton(StreamTransport::class, function () {
            $connection = config('realtime.redis_connection', 'default');

            return match (config('realtime.transport', 'polling')) {
                'pubsub' => new PubSubTransport($connection),
                default => new PollingTransport($connection),
            };
        });

        // ADR-130: Audit logger singleton
        $this->app->singleton(AuditLogger::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ADR-903 — controlled clock of browser recipes (local + recipe clone + RECIPE_CLOCK_FILE only)
        \App\Core\System\RecipeClock::apply();
        // ADR-903 — business events re-evaluate the presence incidents of the day (no-op before a company's activation)
        foreach ([\App\Core\Workforce\TimeEntry::class, \App\Core\Workforce\LeaveRequest::class, \App\Core\Workforce\Shift::class] as $model) {
            $model::observe(\App\Modules\Workforce\Presence\PresenceReevaluationObserver::class);
        }

        // ADR-861 — the Shipments module proves who drives (deliveries assigned) ; read by the Core FunctionActivity
        \App\Core\Fields\FunctionActivity::provide(\App\Core\Fields\TagDictionary::DRIVING, \App\Modules\Logistics\Shipments\ShipmentsDrivingEvidence::class);

        // ADR-862 — the cached public theme is forgotten as soon as one of its sources changes
        foreach ([\App\Platform\Models\PlatformSetting::class, \App\Platform\Models\PlatformFontFamily::class, \App\Platform\Models\PlatformFont::class] as $source) {
            $source::saved(fn () => \Illuminate\Support\Facades\Cache::forget(\App\Modules\Infrastructure\Public\Http\PublicThemeController::CACHE_KEY));
            $source::deleted(fn () => \Illuminate\Support\Facades\Cache::forget(\App\Modules\Infrastructure\Public\Http\PublicThemeController::CACHE_KEY));
        }

        // ADR-833 — the retired webhook/deploy.sh pipeline (releases/YYYYMMDD_HHMMSS) may not run any artisan command.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, fn ($event) => \App\Core\System\DeploymentGuard::assertNotLegacyRelease(base_path(), (string) $event->command));

        // ADR-801.1 — `database` sessions record the Company identity in user_id and the Platform identity
        // in platform_user_id (each with its own FK), instead of "whatever guard is the default".
        \Illuminate\Support\Facades\Session::extend('database', fn ($app) => new \App\Core\Auth\ScopedDatabaseSessionHandler(
            $app['db']->connection($app['config']->get('session.connection')),
            $app['config']->get('session.table'),
            $app['config']->get('session.lifetime'),
            $app,
        ));

        \App\Core\Notifications\Listeners\PlatformPaymentCollectedNotifier::register(); // ADR-781
        \App\Modules\Workforce\Employees\Listeners\PositionChangeRequests::register(); // ADR-818
        \App\Core\Documents\Satisfaction\DocumentProofRegistry::register(\App\Modules\Workforce\Documents\SignedContractProof::class); // ADR-819
        \App\Modules\Workforce\Documents\SignedContractProof::register(); // ADR-819
        \App\Core\Billing\Metrics\BusinessMetricRegistry::register(\App\Modules\Workforce\Billing\EmployeesMetric::class); // BILL-SEAT-01

        Relation::enforceMorphMap([
            'user' => User::class,
            'company' => Company::class,
            'platform_user' => PlatformUser::class,
            // ADR-795 (L5) : valeurs dynamiques RH portées par la fiche salarié (isolée par société)
            'employee' => \App\Core\Workforce\Employee::class,
            // ADR-795.1 : données propres à la société d'un membre SANS fiche RH (jamais sur le compte)
            'membership' => \App\Core\Models\Membership::class,
            // ADR-757 (DMS M1): owners polymorphes des versions documentaires
            'member_document' => \App\Core\Documents\MemberDocument::class,
            'company_document' => \App\Core\Documents\CompanyDocument::class,
        ]);

        // ADR-733 (P0-D): hygiène du contexte tenant autour de chaque job (worker ou sync) — ardoise
        // vierge avant, restauration du contexte ambiant après. Empêche la contamination/résidu entre
        // jobs et les retries réutilisant un ancien tenant.
        \Illuminate\Support\Facades\Queue::before(fn () => \App\Core\Tenancy\QueueTenancyHygiene::before());
        \Illuminate\Support\Facades\Queue::after(fn () => \App\Core\Tenancy\QueueTenancyHygiene::after());
        \Illuminate\Support\Facades\Queue::exceptionOccurred(fn () => \App\Core\Tenancy\QueueTenancyHygiene::after());

        // ADR-469: Observe platform alerts for critical notification + escalation
        PlatformAlert::observe(PlatformAlertObserver::class);

        // ADR-868 — living core: bus consumers + module live contracts (domain events for every write path).
        \App\Core\Live\LiveDispatcher::register(\App\Core\Live\BroadcastConsumer::class);
        \App\Core\Live\LiveDispatcher::register(\App\Modules\Integrations\Webhooks\WebhookConsumer::class);
        // ADR-967.10 (LC-2) — Platform live journal : facts captured by the Live Cockpit module's model hooks, then
        // invalidation + signal (never a value) by its consumer
        \App\Modules\Platform\LiveCockpit\Live\CockpitLiveSources::register();
        \App\Core\Live\Platform\PlatformLiveEvents::consume('live_cockpit', fn ($e) => app(\App\Modules\Platform\LiveCockpit\Live\CockpitLiveDispatch::class)($e));
        \App\Modules\Workforce\Ai\WorkforceAiTools::register(); // ADR-872 — tools declared by the module // ADR-871 — outgoing webhooks on the same bus
        \App\Modules\Workforce\Live\WorkforceLive::boot();
        \App\Modules\Workforce\Absences\AbsenceFileService::boot(); // Finalisation 2 (ADR-908) : every absence opens its file

        // ADR-124: Boot payment module registry
        PaymentRegistry::boot();

        // ADR-412: Boot AI provider registry
        \App\Core\Ai\AiProviderRegistry::boot();

        // ADR-436: Register AI module contracts
        \App\Core\Ai\AiModuleContractRegistry::register(new \App\Core\Documents\DocumentAiModule);

        // ADR-437: Register workflow triggers (topics that can trigger company workflows)
        \App\Core\Automation\WorkflowTriggerRegistry::register('document.updated', 'Document mis à jour', [
            ['field' => 'ai_status', 'type' => 'string', 'label' => 'Statut AI'],
            ['field' => 'status', 'type' => 'string', 'label' => 'Statut document'],
        ], [
            ['type' => 'send_notification', 'label' => 'Envoyer notification'],
            ['type' => 'webhook', 'label' => 'Appeler webhook'],
        ]);
        \App\Core\Automation\WorkflowTriggerRegistry::register('members.changed', 'Membre modifié', [
            ['field' => 'action', 'type' => 'string', 'label' => 'Action'],
        ], [
            ['type' => 'send_notification', 'label' => 'Envoyer notification'],
            ['type' => 'webhook', 'label' => 'Appeler webhook'],
        ]);
        \App\Core\Automation\WorkflowTriggerRegistry::register('plan.changed', 'Plan modifié', [], [
            ['type' => 'send_notification', 'label' => 'Envoyer notification'],
            ['type' => 'log', 'label' => 'Écrire dans le log'],
        ]);
        \App\Core\Automation\WorkflowTriggerRegistry::register('modules.changed', 'Module activé/désactivé', [
            ['field' => 'action', 'type' => 'string', 'label' => 'Action'],
        ], [
            ['type' => 'send_notification', 'label' => 'Envoyer notification'],
        ]);
        \App\Core\Automation\WorkflowTriggerRegistry::register('rbac.changed', 'Rôle ou permission modifié', [], [
            ['type' => 'send_notification', 'label' => 'Envoyer notification'],
        ]);

        // ADR-149: Boot dashboard widget registry (convention-based discovery)
        \App\Modules\Dashboard\DashboardWidgetRegistry::boot();

        // W-HR-UX-4 / ADR-968.8 — last_login_at = the LAST successful authentication (it was written on the first one only,
        // so it froze). Not a presence : « connected now » comes from the presence mechanism, never from this date. Its
        // consumers read « has ever signed in » (not null) — unchanged. Silent write (no business events).
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Login::class,
            function (\Illuminate\Auth\Events\Login $event): void {
                if ($event->user instanceof \App\Core\Models\User) {
                    $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                }
            },
        );

        // ADR-149: Auto-inject widgets when module enabled for company
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            \App\Modules\Dashboard\Listeners\InjectModuleWidgets::class,
        );

        // ADR-224: Addon billing — invoice on enable, credit on disable
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            \App\Core\Billing\Listeners\AddonBillingListener::class,
        );

        // W-HR-UX-5 (P3): seed les types de congés quand le module workforce_leave est activé.
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            \App\Modules\Workforce\Listeners\SeedLeaveTypesOnModuleEnabled::class,
        );
        // ADR-921 — a copy received from the convention becomes « overridden » as soon as the company edits it
        \App\Core\Workforce\JobRole::observe(\App\Modules\Workforce\Conventions\ConventionCopyProvenance::class);
        \App\Core\Workforce\LeaveType::observe(\App\Modules\Workforce\Conventions\ConventionCopyProvenance::class);
        // ADR-928 — the deduced population (function, classification, contract) is re-read after any of them changes
        foreach ([\App\Core\Workforce\Employee::class, \App\Core\Workforce\JobRole::class, \App\Core\Workforce\EmploymentContract::class, \App\Core\Workforce\ConventionCollectiveRule::class] as $m) {
            $m::saved(fn () => \App\Core\Workforce\Conventions\PopulationInference::flush());
        }
        // ADR-918.1 — a module activated later : the convention presets it makes usable are proposed (never written)
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            \App\Modules\Workforce\Conventions\ConventionPresetsOnModuleEnabled::class,
        );
        // ADR-803 — nouvelle activation d'un module configurable → état « à configurer » (aucun droit attribué).
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            \App\Core\Modules\Setup\CreateSetupOnModuleEnabled::class,
        );
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleDisabled::class,
            \App\Core\Billing\Listeners\AddonCreditListener::class,
        );
        // ADR-965.2 — every change of the right of use is DATED centrally (after commit, once per company) : activation
        // reasons (engine, dependencies, plan), add-on subscriptions, the company's plan / jobdomain / status
        $recordStates = fn ($m) => \App\Core\Modules\ModuleStateRecorder::recordAfterCommit((int) $m->company_id);
        // the engine removes reasons in bulk (no model event) : its own events date enable / disable and their cascades
        foreach ([\App\Core\Events\ModuleEnabled::class, \App\Core\Events\ModuleDisabled::class] as $event) {
            \Illuminate\Support\Facades\Event::listen($event, fn ($e) => \App\Core\Modules\ModuleStateRecorder::recordAfterCommit((int) $e->company->id));
        }
        foreach ([\App\Core\Modules\CompanyModuleActivationReason::class, \App\Core\Billing\CompanyAddonSubscription::class] as $m) {
            $m::saved($recordStates);
            $m::deleted($recordStates);
        }
        // COM-FIX-01 (round 5/6) — a requirement acquired (Workforce, any path) : the preview modules the profile grants over it
        // switch on at once (Incidents, then Discipline), without the command. Registered LAST among the ModuleEnabled
        // listeners (after AddonBillingListener) and never throwing : the requirement is always billed first.
        \Illuminate\Support\Facades\Event::listen(
            \App\Core\Events\ModuleEnabled::class,
            fn (\App\Core\Events\ModuleEnabled $e) => \App\Core\Modules\ProfileGrantedModules::onModuleEnabled($e),
        );
        \App\Core\Models\Company::saved(function (\App\Core\Models\Company $c) {
            if ($c->wasRecentlyCreated || $c->wasChanged(['plan_key', 'jobdomain_key', 'status'])) {
                \App\Core\Modules\ModuleStateRecorder::recordAfterCommit((int) $c->id);
            }
        });

        // ADR-446: Email event subscriber for delivery tracking
        \Illuminate\Support\Facades\Event::subscribe(
            \App\Core\Email\EmailEventSubscriber::class,
        );

        // ADR-318: Rate limiter for async reconciliation jobs
        \Illuminate\Support\Facades\RateLimiter::for('billing-reconcile', function (object $job) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10);
        });

        // ADR-081: Remove Vite hot file outside local — prevents production
        // from loading dev server assets (:5173) if the file leaks.
        if (! $this->app->environment('local')) {
            $hotFile = public_path('hot');

            if (file_exists($hotFile)) {
                @unlink($hotFile);
            }
        }

        // ADR-098: Load module-local migrations and routes
        $this->loadModuleAssets();
    }

    /**
     * Load migrations and routes from module directories (new pattern only).
     * Existing modules keep centralized migrations/routes — this enables
     * new modules to colocate their own.
     */
    private function loadModuleAssets(): void
    {
        $modulesBase = app_path('Modules');

        // Module-local migrations (app/Modules/**/database/migrations/)
        foreach (glob($modulesBase.'/*/*/database/migrations') ?: [] as $path) {
            $this->loadMigrationsFrom($path);
        }

        // Module-local routes (app/Modules/**/routes/company.php or platform.php)
        // Each file declares its own middleware — matches patterns from bootstrap/app.php
        foreach (['company', 'platform'] as $type) {
            foreach (glob($modulesBase."/*/*/routes/{$type}.php") ?: [] as $routeFile) {
                require_once $routeFile;
            }
        }
    }
}
