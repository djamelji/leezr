<?php

namespace App\Company\Http\Middleware;

use App\Company\Security\CompanyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unified company access middleware.
 *
 * Usage: company.access:{ability},{key?}
 *
 * Examples:
 *   company.access:access-surface,structure
 *   company.access:use-permission,shipments.view
 *   company.access:use-module,logistics_shipments
 *   company.access:manage-structure
 */
class EnsureCompanyAccess
{
    private const ABILITY_CONTEXT_KEY = [
        'access-surface' => 'surface',
        'use-module' => 'module',
        'use-permission' => 'permission',
        'use-any-permission' => 'permissions', // liste « a|b » : au moins une requise
        'manage-structure' => null,
    ];

    public function handle(Request $request, Closure $next, string $ability, ?string $key = null): Response
    {
        $company = $request->attributes->get('company');

        if (!$company) {
            return response()->json([
                'message' => 'Company context not set.',
            ], 500);
        }

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Authentication required.',
            ], 401);
        }

        $contextKey = self::ABILITY_CONTEXT_KEY[$ability] ?? null;
        $context = $contextKey && $key ? [$contextKey => $key] : [];

        // P3-b — a route DECLARED as a historical read of its module (module.history) stays open for an archived module ;
        // the route's own permission and every other check still apply after this one
        // (evaluated once : the access check is not repeated on every gated request)
        $allowed = CompanyAccess::can($user, $company, $ability, $context);
        if (! $allowed && $ability === 'use-module' && $key
            && \App\Core\Modules\ModuleHistoryAccess::allows($request, $company, $key)) {
            return $next($request);
        }

        if (! $allowed) {
            $message = match ($ability) {
                // ADR-970.3 — in the person's language, never a permission key (the key stays in `debug`, debug only)
                'access-surface' => __('access.surface_restricted'),
                // ADR-950.1 (was a raw English text with the module key) ; EMP-FIX-01 (E2) : worded for the reader
                'use-module' => CompanyAccess::moduleInactiveMessage($user, $company),
                'use-permission', 'use-any-permission' => __('access.permission_required'),
                'manage-structure' => __('access.administrative_required'),
                default => __('access.denied'),
            };

            return response()->json([
                'message' => $message,
                // EMP-FIX-01 (E2) — a stable reason for the client when a module is off (the message is worded for the reader)
                ...($ability === 'use-module' ? ['code' => 'module_inactive'] : []),
                'debug' => config('app.debug') ? [
                    'ability' => $ability,
                    'key' => $key,
                    'company_id' => $company->id,
                    'user_id' => $user->id,
                ] : null,
            ], 403);
        }

        return $next($request);
    }
}
