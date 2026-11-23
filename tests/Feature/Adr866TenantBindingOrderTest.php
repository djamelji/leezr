<?php

namespace Tests\Feature;

use App\Company\Http\Middleware\SetCompanyContext;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Tests\TestCase;

/**
 * ADR-866 (P0) — invariant: on EVERY route that binds a Company context, the context is bound BEFORE implicit
 * route-model binding. Otherwise CompanyScope is a no-op while `{model}` parameters are resolved, and a member of
 * another company can reach a record by its id (found while fixing the workflow-webhook SSRF).
 */
class Adr866TenantBindingOrderTest extends TestCase
{
    public function test_company_context_precedes_model_binding_on_every_company_route(): void
    {
        $router = app('router');
        $checked = 0;
        $violations = [];
        foreach ($router->getRoutes() as $route) {
            $stack = array_map(fn ($m) => is_string($m) ? explode(':', $m)[0] : get_class($m), $router->gatherRouteMiddleware($route));
            $ctx = array_search(SetCompanyContext::class, $stack, true);
            if ($ctx === false) {
                continue;
            }
            $checked++;
            $bind = array_search(SubstituteBindings::class, $stack, true);
            if ($bind !== false && $bind < $ctx) {
                $violations[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        $this->assertGreaterThan(100, $checked, 'company routes were inspected');
        $this->assertSame([], $violations, 'Company context must be bound before model binding');
    }
}
