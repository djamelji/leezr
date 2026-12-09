<?php

namespace App\Modules\Workforce\Security;

use App\Core\Workforce\Shift;
use App\Modules\Workforce\Http\Concerns\PlanningScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-962.13 — PLANNING WRITE PERIMETER of a shift write (create, bulk create, edit, delete, cancel, duplicate).
 *
 * `workforce.planning_manage` grants the ACTION ; the PERIMETER is the existing planning write scope
 * (`PlanningScope::planningScope`, ADR-816/848) : company-wide for HR (view + manage) or a publisher, otherwise
 * oneself + direct reports. Checked on the shift's CURRENT owner (`{id}` route param) and on every target person
 * named by the body (`employee_id`, `employee_ids[]`, `target_employee_id`) — the « source ET cible » rule of the
 * planning RBAC matrix (ADR-705 v2). A shift of another company is left to the controller (404).
 */
class EnsurePlanningWriteInScope
{
    use PlanningScope;

    public function handle(Request $request, Closure $next): Response
    {
        $visible = $this->planningScope($request);
        if ($visible === null) {
            return $next($request);
        }

        $ids = array_merge((array) $request->input('employee_id'), (array) $request->input('employee_ids'), (array) $request->input('target_employee_id'));
        if ($request->route('id') !== null) {
            $ids[] = Shift::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->whereKey((int) $request->route('id'))->value('employee_id');
        }

        foreach (array_filter($ids, 'is_numeric') as $id) {
            if (! in_array((int) $id, $visible, true)) {
                return response()->json(['message' => 'Collaborateur hors de votre périmètre de gestion.'], 403);
            }
        }

        return $next($request);
    }
}
