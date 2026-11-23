<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware(['api', 'auth:sanctum', 'company.context', 'business.access', 'session.governance'])
                ->prefix('api')
                ->group(base_path('routes/company.php'));

            Route::middleware(['api'])
                ->prefix('api/platform')
                ->group(base_path('routes/platform.php'));

            // ADR-868 — WebSocket channel authorisation for the SPA (Sanctum cookie session, CSRF handled by statefulApi).
            // Single entry point (no default /broadcasting/auth web route).
            \Illuminate\Support\Facades\Broadcast::routes(['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']]);
            require base_path('routes/channels.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // SPA: redirect unauthenticated non-JSON requests to /login (avoids Route [login] not defined)
        $middleware->redirectGuestsTo('/login');
        $middleware->alias([
            'company.context' => \App\Company\Http\Middleware\SetCompanyContext::class,
            'business.access' => \App\Company\Http\Middleware\EnsureBusinessAccess::class,
            'company.access' => \App\Company\Http\Middleware\EnsureCompanyAccess::class,
            'module.active' => \App\Http\Middleware\EnsureModuleActive::class,

            'platform.permission' => \App\Platform\Http\Middleware\EnsurePlatformPermission::class,
            'platform.company.scope' => \App\Modules\Platform\Companies\Http\Middleware\EnsureCompanyVisibleToOperator::class, // ADR-834
            'platform.2fa' => \App\Http\Middleware\RequirePlatform2FA::class,

            'session.governance' => \App\Http\Middleware\SessionGovernance::class,

            'maintenance.check' => \App\Modules\Platform\Maintenance\MaintenanceMode::class,
        ]);

        $middleware->appendToGroup('api', \App\Http\Middleware\CorrelationIdMiddleware::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\AddBuildVersion::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\NoCacheHeaders::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SecurityHeadersMiddleware::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ApplyRequestLocale::class); // ADR-818

        $middleware->statefulApi();

        // ADR-866 (P0 tenant isolation) — the Company context MUST be bound before implicit route-model binding:
        // otherwise `{workflowRule}`-style parameters are resolved while CompanyScope is a no-op, and a member of
        // company B could read or change company A's record. SetCompanyContext only needs the authenticated user.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Company\Http\Middleware\SetCompanyContext::class,
        );

        // ADR-770 : le rapporteur d'erreurs frontend poste par `navigator.sendBeacon`, qui ne peut pas
        // porter l'en-tête X-XSRF-TOKEN. Depuis l'origine de la SPA (stateful Sanctum) il recevait 419 :
        // toute la télémétrie cliente était perdue. Ce puits de logs est public, limité en débit,
        // validé, sans effet sur l'état ni sur la session — seul chemin exempté.
        $middleware->validateCsrfTokens(except: ['api/runtime-error']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // ADR-829 (D-20) — every /api/* route answers in JSON, whatever the Accept header : an EventSource
        // (Accept: text/event-stream) without a session got a 302 to the HTML login page instead of a 401.
        // 401 = not authenticated, 403 = authenticated but not allowed, 429 = capacity ; never an HTML page.
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
    })->create();
