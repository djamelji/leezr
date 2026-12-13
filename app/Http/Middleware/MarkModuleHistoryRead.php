<?php

namespace App\Http\Middleware;

use App\Core\Modules\ModuleLifecycle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P3-b — `module.history:{module}` declares a route as a historical read of that module (ModuleHistoryAccess). By itself it
 * opens nothing : the company access middleware consults it. Reached for an archived module, the response says so
 * (X-Leezr-Module-State : archived) — the screen shows its read-only state from the server, never guessed.
 */
class MarkModuleHistoryRead
{
    public function handle(Request $request, Closure $next, string $moduleKey): Response
    {
        $response = $next($request);
        $company = $request->attributes->get('company');
        if ($company && ModuleLifecycle::state($company, $moduleKey) === ModuleLifecycle::ARCHIVED) {
            $response->headers->set('X-Leezr-Module-State', 'archived');
        }

        return $response;
    }
}
