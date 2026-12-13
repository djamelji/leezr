<?php

namespace App\Core\Modules;

use App\Core\Models\Company;
use Illuminate\Http\Request;

/**
 * P3-b — consulting the history of a deactivated module : an EXPLICIT policy, closed by default.
 *
 * A deactivated module's routes stay refused (module gate). The only exception : a route its module DECLARES as a
 * historical read, by the route marker `module.history:{module}` — never inferred from the HTTP method. It opens only when
 * the module is archived for this company (deactivated after being used : ModuleLifecycle::state), never for a module
 * never used. Everything else still applies, cumulatively, through the route's own middleware : company isolation and
 * account state (company context, business access), the route's own permission, the person's perimeter in the read model.
 * No write is declared : a test keeps every declared route a GET carrying a permission. Operational automations stay
 * paused (ModuleAutomationGuard reads the gate, which this does not open). Nothing is deleted, reactivation is unchanged.
 */
final class ModuleHistoryAccess
{
    public const MARKER = 'module.history';

    /** the module this route declares as a historical read, or null */
    public static function declaredModule(Request $request): ?string
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $m) {
            if (is_string($m) && str_starts_with($m, self::MARKER.':')) {
                return substr($m, strlen(self::MARKER) + 1);
            }
        }

        return null;
    }

    /** @return list<string> the modules that declare at least one historical read (the screens can offer it) */
    public static function declaredModules(): array
    {
        static $keys = null;
        if ($keys === null) {
            $keys = [];
            foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
                foreach ($route->gatherMiddleware() as $m) {
                    if (is_string($m) && str_starts_with($m, self::MARKER.':')) {
                        $keys[substr($m, strlen(self::MARKER) + 1)] = true;
                    }
                }
            }
            $keys = array_keys($keys);
        }

        return $keys;
    }

    /** the module gate refused this module : may this request read its history ? */
    public static function allows(Request $request, Company $company, string $moduleKey): bool
    {
        return self::declaredModule($request) === $moduleKey
            && ModuleLifecycle::state($company, $moduleKey) === ModuleLifecycle::ARCHIVED;
    }
}
