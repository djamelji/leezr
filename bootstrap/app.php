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
            Route::middleware(['api', 'auth:sanctum', 'company.context', 'business.access', 'contract.open', 'session.governance'])
                ->prefix('api')
                ->group(base_path('routes/company.php'));

            Route::middleware(['api'])
                ->prefix('api/platform')
                ->group(base_path('routes/platform.php'));

            // ADR-871 — public API v1: machine identities only (no session, no cookie, no X-Company-Id), own stack.
            Route::middleware([\Illuminate\Routing\Middleware\SubstituteBindings::class])
                ->prefix('api/v1')
                ->group(base_path('routes/integration_v1.php'));

            // ADR-967.1 — paired devices : machine identities, own stack like api/v1 (no session, no Sanctum, no CSRF middleware).
            Route::middleware([\Illuminate\Routing\Middleware\SubstituteBindings::class])
                ->prefix('api/device')
                ->group(base_path('routes/device.php'));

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
            'api.v1' => \App\Modules\Integrations\Api\Http\ApiAuthenticate::class, // ADR-871
            'api.idempotency' => \App\Modules\Integrations\Api\Http\ApiIdempotency::class, // ADR-871
            'device.auth' => \App\Modules\Platform\Devices\Http\AuthenticateDevice::class, // ADR-967.1
            'business.access' => \App\Company\Http\Middleware\EnsureBusinessAccess::class,
            'contract.open' => \App\Company\Http\Middleware\EnsureContractOpen::class, // P4-a
            'company.access' => \App\Company\Http\Middleware\EnsureCompanyAccess::class,
            'module.active' => \App\Http\Middleware\EnsureModuleActive::class,
            'module.history' => \App\Http\Middleware\MarkModuleHistoryRead::class, // P3-b : a declared historical read

            'platform.permission' => \App\Platform\Http\Middleware\EnsurePlatformPermission::class,
            'platform.company.scope' => \App\Modules\Platform\Companies\Http\Middleware\EnsureCompanyVisibleToOperator::class, // ADR-834
            'platform.2fa' => \App\Http\Middleware\RequirePlatform2FA::class,

            'session.governance' => \App\Http\Middleware\SessionGovernance::class,

            'maintenance.check' => \App\Modules\Platform\Maintenance\MaintenanceMode::class,
        ]);

        $middleware->appendToGroup('web', \App\Http\Middleware\StrictTransportSecurity::class); // SSL diagnostic : HSTS on pages too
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
        // ADR-974.8 — a download ticket is never flashed into the session (an /api/* error is JSON anyway : defence in depth)
        $exceptions->dontFlash(['ticket']);
        // ADR-871 — the public API v1 answers every error in RFC 9457 problem+json.
        // ADR-889 — a database error never reaches the user as raw SQL (toasts showed SQLSTATE with the query) : the API
        // answers a generic message with the correlation reference ; the full exception is still reported to the log.
        // BILL-SEAT-01 (P1-P4) — a price that cannot be determined is refused as such (422), never read as 0
        $exceptions->render(function (\App\Core\Modules\Pricing\UndeterminedPriceException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => __('modules.activation.pricing_undetermined', ['module' => \App\Core\Modules\ModuleActivationEngine::label($e->moduleKey)]),
                    'reason' => 'pricing_undetermined', 'module' => $e->moduleKey], 422);
            }
        });
        $exceptions->render(function (\Illuminate\Database\QueryException $e, $request) {
            if ($request->is('api/*')) {
                $ref = (string) ($request->attributes->get('correlation_id') ?: \Illuminate\Support\Str::uuid());

                return response()->json(['message' => __('system.server_error', ['ref' => substr($ref, 0, 8)]), 'reference' => $ref], 500);
            }
        });
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/v1/*')) {
                return \App\Modules\Integrations\Api\ApiProblem::make(422, 'Validation failed', $e->getMessage(),
                    collect($e->errors())->map(fn ($m, $f) => ['field' => $f, 'message' => $m[0]])->values()->all());
            }
        });
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            if ($request->is('api/v1/*')) {
                return \App\Modules\Integrations\Api\ApiProblem::make($e->getStatusCode(), $e->getStatusCode() === 404 ? 'Not found' : 'Error', $e->getMessage());
            }
        });
    })->create();
