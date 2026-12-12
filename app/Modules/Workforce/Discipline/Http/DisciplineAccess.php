<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\Request;

/**
 * ADR-962.79 / 962.80 — who may do what, never about oneself (ADR-962.78 rev. 3 C8). Two modules :
 *  - `workforce_incidents` : declare (a manager on his direct reports ; an incidents reviewer or HR on anyone),
 *    examine (`review`), read every incident (`view`) — a declarer only sees what HE declared ;
 *  - `workforce_discipline` : the facts registry (`view`, `facts_review`), only while the module is active.
 */
final class DisciplineAccess
{
    public static function isSelf(Request $request, int $employeeId): bool
    {
        return WorkforceAccess::requesterEmployee($request)?->id === $employeeId;
    }

    public static function canDeclare(Request $request, int $employeeId): bool
    {
        if (self::isSelf($request, $employeeId) || ! WorkforceAccess::can($request, 'workforce_incidents.declare')) {
            return false;
        }
        if (WorkforceAccess::hasViewAll($request, 'employee') || WorkforceAccess::can($request, 'workforce_incidents.review')) { // HR : company
            return true;
        }
        $self = WorkforceAccess::requesterEmployee($request);

        return $self && Employee::withoutCompanyScope()->where('company_id', $self->company_id)->where('id', $employeeId)->where('manager_id', $self->id)->exists();
    }

    public static function canReview(Request $request, int $employeeId): bool
    {
        return ! self::isSelf($request, $employeeId) && WorkforceAccess::can($request, 'workforce_incidents.review');
    }

    public static function canView(Request $request, int $employeeId): bool
    {
        return ! self::isSelf($request, $employeeId)
            && (WorkforceAccess::can($request, 'workforce_incidents.view') || WorkforceAccess::can($request, 'workforce_incidents.review'));
    }

    public static function disciplineActive(Request $request): bool
    {
        $company = $request->attributes->get('company');

        return $company && ModuleGate::isActive($company, 'workforce_discipline');
    }

    public static function canViewFacts(Request $request, int $employeeId): bool
    {
        return self::disciplineActive($request) && ! self::isSelf($request, $employeeId)
            && (WorkforceAccess::can($request, 'workforce_discipline.view') || WorkforceAccess::can($request, 'workforce_discipline.facts_review'));
    }

    /**
     * ADR-966.21 — read a disciplinary case and its letters : the canonical rule, shared by the case routes and by any
     * generic route reaching one of its documents (GeneratedDocumentAccess). Never about oneself.
     */
    public static function canReadCase(Request $request, int $employeeId): bool
    {
        return self::canOpen($request, $employeeId) || self::canViewFacts($request, $employeeId) || self::canDecide($request, $employeeId) || self::canNotify($request, $employeeId);
    }

    /** ADR-966.21 — whether the requester reads cases at all (company-wide rights ; oneself still excluded by canReadCase). */
    public static function readsCases(Request $request): bool
    {
        return self::disciplineActive($request) && collect(['view', 'facts_review', 'open', 'decide', 'notify'])->contains(fn ($p) => WorkforceAccess::can($request, "workforce_discipline.$p"));
    }

    /** ADR-962.81 — open and conduct a disciplinary case (never about oneself). */
    public static function canOpen(Request $request, int $employeeId): bool
    {
        return self::disciplineActive($request) && ! self::isSelf($request, $employeeId) && WorkforceAccess::can($request, 'workforce_discipline.open');
    }

    /** ADR-962.82 — prepare / approve / pronounce a decision ; record its notification (never about oneself). */
    public static function canDecide(Request $request, int $employeeId): bool
    {
        return self::disciplineActive($request) && ! self::isSelf($request, $employeeId) && WorkforceAccess::can($request, 'workforce_discipline.decide');
    }

    public static function canNotify(Request $request, int $employeeId): bool
    {
        return self::disciplineActive($request) && ! self::isSelf($request, $employeeId) && WorkforceAccess::can($request, 'workforce_discipline.notify');
    }

    public static function canSettings(Request $request): bool
    {
        return self::disciplineActive($request) && WorkforceAccess::can($request, 'workforce_discipline.settings');
    }

    public static function canReviewFacts(Request $request, int $employeeId): bool
    {
        return self::disciplineActive($request) && ! self::isSelf($request, $employeeId) && WorkforceAccess::can($request, 'workforce_discipline.facts_review');
    }
}
