<?php

namespace App\Company\Http\Middleware;

use App\Core\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class SetCompanyContext
{
    public function handle(Request $request, Closure $next): Response
    {
        // ADR-125: Accept company ID from query parameter as fallback
        // (EventSource API does not support custom headers)
        $companyId = $request->header('X-Company-Id') ?? $request->query('company_id');

        if (!$companyId) {
            return response()->json([
                'message' => 'X-Company-Id header is required.',
            ], 400);
        }

        $company = Company::find($companyId);

        if (!$company) {
            return response()->json([
                'message' => 'Company not found.',
            ], 404);
        }

        // BILL-SEAT-01 (Q11) — a commercial suspension keeps the person's own documents readable (personal GET surface only)
        if ($company->isSuspended() && !self::isSuspendedBypass($request)
            && ! \App\Company\Security\BillingSuspensionPersonalAccess::companyOpen($company, $request)) {
            return response()->json([
                'message' => 'This company is currently suspended.',
                'code' => 'company_suspended', // ADR-847 : the SPA shows its own translated explanation
            ], 403);
        }

        $user = $request->user();
        // ADR-940.1 : ONE fresh membership query per request, reused by every permission check of the request
        $user->forgetRequestMemberships();
        $user->rememberRequestMembership($company, $user->membershipFor($company));

        if (!$user->isMemberOf($company)) {
            return response()->json([
                'message' => 'You are not a member of this company.',
            ], 403);
        }

        // Runtime invariant: non-owner memberships MUST have a CompanyRole
        $membership = $user->membershipFor($company);

        // PRODUCT-SECURITY-1 (ADR-688): a suspended membership blocks ALL company access
        // SERVER-SIDE (every endpoint, SSE included) — effective on the next request, since
        // auth is pure cookie SPA and the membership is re-queried each request. Owner cannot
        // be suspended (guarded at the action), so this never locks the company's owner out.
        if ($membership && $membership->isSuspended()) {
            return response()->json([
                'message' => 'Your access to this company has been suspended.',
                'code' => 'membership_suspended',
            ], 403);
        }

        // ADR-940 / 940.1 : a departed employee's access follows the departure policy at EVERY request, whether or not
        // the departure has been finalised (scheduler, reads) : after the exit, an access kept until a date is limited
        // to the PERSONAL read-only surface (own documents, payslips, signatures, profile) — never the former
        // operational rights ; past that date, nothing. The due application runs once here (idempotent, no write
        // when done) so an owner's hand-over happens even if nobody opened the people list.
        $departure = $membership ? \App\Modules\Workforce\Departures\DepartureAccess::state((int) $company->id, (int) $user->id) : null;
        if ($departure !== null) {
            app(\App\Modules\Workforce\Departures\DepartureService::class)->applyDue((int) $company->id);
            if ($departure === 'ended' || ! \App\Modules\Workforce\Departures\DepartureAccess::personalRequest($request)) {
                return response()->json([
                    'message' => $departure === 'ended' ? 'Your access to this company has ended with your departure.'
                        : 'Since your departure, only your personal documents remain available.',
                    'code' => 'membership_suspended',
                    'reason' => $departure === 'ended' ? 'departure' : 'departure_personal_only',
                ], 403);
            }
            $user->forgetRequestMemberships(); // the hand-over may have changed it
        }

        if ($membership && !$membership->isOwner() && $membership->company_role_id === null) {
            Log::critical('RBAC invariant violation: non-owner membership without CompanyRole', [
                'user_id' => $user->id,
                'company_id' => $company->id,
                'membership_id' => $membership->id,
            ]);

            return response()->json([
                'message' => 'Account configuration error. Contact your administrator.',
            ], 403);
        }

        $request->merge(['company' => $company]);
        $request->attributes->set('company', $company);
        $request->attributes->set('company_id', $company->id);

        // ADR-432: Bind company to container for CompanyScope global scope
        app()->instance('company.context', $company);

        try {
            return $next($request);
        } finally {
            $user->forgetRequestMemberships();
        }
    }

    /**
     * ADR-432: Clear company context after request to prevent bleed
     * between requests (important for tests and queue workers).
     */
    public function terminate(Request $request, Response $response): void
    {
        app()->forgetInstance('company.context');
        $u = $request->user();
        if ($u instanceof \App\Core\Models\User) {
            $u->forgetRequestMemberships(); // ADR-940.1 : never carried to the next request
        }
    }

    /**
     * ADR-257 / P0-COMMERCE (ADR-734): routes a SUSPENDED company must still reach
     * so it can regularize and recover access — never business features.
     *
     *   - api/billing/      : see what is owed, pay, add a card, change plan (regularization)
     *   - api/company/plan  : upgrade/downgrade to a payable plan to regularize
     *   - api/support/      : contact support about the suspension
     *   - api/company/lifecycle, api/company/data-exports : ADR-846 — read where the company stands and RETRIEVE its
     *     data (owner + password, or the designated recipient) ; exact paths, no business route behind them
     *
     * Administrative reactivation runs on the Platform guard (routes/platform.php),
     * not this company stack. Everything else stays 403 while suspended.
     *
     * This deliberately mirrors EnsureBusinessAccess::ALLOWED_MUTATION_PREFIXES for
     * billing/plan so the two gates agree on the regularization surface.
     */
    private const SUSPENDED_BYPASS_PREFIXES = [
        'api/billing/',
        'api/company/plan',
        'api/support/',
        'api/company/lifecycle',      // ADR-846 (exact path — see isSuspendedBypass)
        'api/company/data-exports',   // ADR-846 : POST request, GET {id}/download
    ];

    /**
     * ADR-982 (P2) — the « Company data » page while suspended : read the extractions one may see (the server filters them)
     * and request one (the owner only : DataExtractController::companyStore). Withdrawing stays closed.
     */
    private static function isDataExtractRecovery(Request $request): bool
    {
        $path = $request->path();

        return ($request->isMethod('GET') && ($path === 'api/company/data-extracts' || preg_match('#^api/company/data-extracts/(\d+|options)$#', $path) === 1))
            || ($request->isMethod('POST') && $path === 'api/company/data-extracts');
    }

    private static function isSuspendedBypass(Request $request): bool
    {
        if (self::isDataExtractRecovery($request)) {
            return true;
        }
        $path = $request->path();

        foreach (self::SUSPENDED_BYPASS_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
