<?php

namespace App\Company\Http\Middleware;

use App\Core\Billing\Closure\ContractClosure;
use App\Core\Billing\Closure\ContractClosureService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P4-a (D-P4-2) — once the recovery window after the end of a contract is over, the company keeps ONLY what it strictly
 * needs : its invoices and payments (and subscribing again), support, its notifications, its own account security, the
 * screen that says where it stands, and the handover of the archives it requested before the deadline. Every other company
 * API answers 403 contract_closed — reads included. During the window nothing changes here (EnsureBusinessAccess already
 * keeps reads, billing and extraction). Decided live from the deadline on the company row : no query while under contract.
 * A valid new subscription reopens everything on the spot (ContractClosureService::phase).
 */
class EnsureContractOpen
{
    /** Paths kept after the window, any verb (prefix match on the path under api/). */
    private const KEPT_PREFIXES = [
        'api/billing/', 'api/company/plan', 'api/support/', 'api/notifications', 'api/2fa', 'api/realtime/stream',
        'api/company/data-exports/', // the handover : ticket / download of an archive requested BEFORE the deadline (checked there)
    ];

    /** Reads kept after the window (exact paths) : the application shell and the closure screen. */
    private const KEPT_READS = [
        'api/company', 'api/company/lifecycle', 'api/company/data-exports', 'api/nav', 'api/feature-flags', 'api/theme-preference',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->attributes->get('company');
        if ($company === null || $company->contract_recovery_until === null || now()->lt($company->contract_recovery_until)) {
            return $next($request);
        }
        if (ContractClosureService::phase($company) !== ContractClosure::CLOSED) {
            return $next($request); // reopened by a valid subscription
        }

        $path = $request->path();
        $read = in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        if (($read && (in_array($path, self::KEPT_READS, true) || preg_match('#^api/company/data-extracts(/\d+)?$#', $path))) || $this->kept($path)) {
            return $next($request);
        }

        $body = [
            'message' => __('contractClosure.closed_message', ['date' => $company->contract_recovery_until->translatedFormat('j F Y')]),
            'code' => 'contract_closed',
            'contract_closed' => true,
        ];

        // a new extraction is no longer possible : 409 on the request itself (the archives already requested stay downloadable)
        return response()->json($body, in_array($path, ['api/company/data-exports', 'api/company/data-extracts'], true) && $request->isMethod('POST') ? 409 : 403);
    }

    private function kept(string $path): bool
    {
        foreach (self::KEPT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
