<?php

namespace App\Modules\Workforce\Departures;

use App\Core\Workforce\Employee;
use Illuminate\Http\Request;

/**
 * ADR-940.1 — what a departed employee may still reach, decided at each request from the dates (no write) :
 *   null       not departed (or last day not passed) : normal rights ;
 *   'personal' exit passed, access explicitly kept until a date : ONLY the personal read-only surface below ;
 *   'ended'    exit passed and no access kept (or its date passed) : nothing.
 * The former operational rights are never kept implicitly.
 */
final class DepartureAccess
{
    /** GET only, matched by whole path segment — the person's own documents, payslips, signed acts, profile, notifications and the shell (nav). */
    private const PERSONAL_PREFIXES = [
        'api/nav', 'api/notifications', 'api/profile', 'api/2fa/status',
        'api/workforce/me/documents', 'api/workforce/me/generated-documents/', 'api/workforce/signature/me',
        // EMP-FIX-01 (Option A) — his own communicable disciplinary items, READ only (incidents and their pieces, notified
        // convocation / sanction letters) ; observations and contest are POST : refused like every write
        'api/workforce/me/work-incidents', 'api/workforce/me/discipline-convocations/', 'api/workforce/me/discipline-sanctions/',
    ];

    private const PERSONAL_EXACT = ['api/workforce/me'];

    public static function state(int $companyId, int $userId, ?string $today = null): ?string
    {
        $today ??= now()->toDateString();
        $e = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('user_id', $userId)
            ->whereNotNull('termination_date')->whereDate('termination_date', '<', $today)->orderByDesc('termination_date')->first();
        if ($e === null || ($e->status !== Employee::STATUS_TERMINATED && \App\Core\Workforce\EmploymentSituation::awaitsFormalities((array) ($e->metadata['departure'] ?? [])))) {
            return null; // a mutual termination not approved yet is not an exit
        }

        return DepartureService::accessEndsOn($e) < $today ? 'ended' : 'personal';
    }

    public static function personalRequest(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }
        $path = ltrim($request->path(), '/');
        if (in_array($path, self::PERSONAL_EXACT, true)) {
            return true;
        }
        // EMP-FIX-01 (round 4, L1) — a prefix is a path segment : the path itself or below it ('…/work-incidents/12'),
        // never a sibling sharing its first letters ('…/work-incidents-export')
        foreach (self::PERSONAL_PREFIXES as $p) {
            $p = rtrim($p, '/');
            if ($path === $p || str_starts_with($path, $p.'/')) {
                return true;
            }
        }

        return false;
    }
}
