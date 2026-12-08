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

        if (!CompanyAccess::can($user, $company, $ability, $context)) {
            $message = match ($ability) {
                'access-surface' => 'Access restricted to management roles.',
                'use-module' => __('modules.inactive_for_company'), // ADR-950.1 (was a raw English text with the module key)
                'use-permission' => "Permission required: {$key}",
                'use-any-permission' => "One of these permissions is required: {$key}",
                'manage-structure' => 'Administrative role required.',
                default => 'Access denied.',
            };

            return response()->json([
                'message' => $message,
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
