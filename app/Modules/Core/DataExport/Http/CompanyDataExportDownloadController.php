<?php

namespace App\Modules\Core\DataExport\Http;

use App\Core\Auth\RecentStepUp;
use App\Core\Auth\TwoFactorService;
use App\Core\DataExport\CompanyDataExport;
use App\Modules\Core\DataExport\Download\DownloadAdmission;
use App\Modules\Core\DataExport\Download\DownloadTickets;
use App\Modules\Core\DataExport\Download\VolumeStream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-974.8 (P1c-5.9) — retrieving an extraction : recent strong authentication, one-time ticket, native download.
 *
 *   GET  /company/data-exports/step-up              which factor is expected, until when the current proof holds
 *   POST /company/data-exports/step-up              { code } (an account with a second factor) | { password } (without)
 *   POST /company/data-exports/{id}/download-ticket { volume? } → { ticket, action, csrf, expires_at }
 *   POST /company/data-exports/download?company_id= form { ticket, _token } → the file (native browser download)
 *   GET  /company/data-exports/{id}/download        same admission and same stream, for an API client ; HEAD : headers only
 *
 * The step-up is never extended by a download, and one proof covers every volume while its window lasts. Every route
 * sits behind the usual chain (auth:sanctum, company.context, business.access, session.governance).
 */
class CompanyDataExportDownloadController
{
    public function stepUpStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $until = $request->hasSession() ? RecentStepUp::validUntil($request->session(), $user, DownloadAdmission::GUARD, DownloadAdmission::FACTORS) : null;

        return response()->json(['factor' => app(TwoFactorService::class)->isEnabled($user) ? RecentStepUp::TOTP : RecentStepUp::PASSWORD,
            'valid_until' => $until?->format(DATE_ATOM)]);
    }

    public function stepUp(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $user = $request->user();
        abort_unless($request->hasSession(), 403, __('companyExport.step_up_required')); // a proof lives in the authenticated session only
        if ($retry = $twoFactor->sensitiveRetryAfter($user)) {
            return response()->json(['message' => __('companyExport.step_up_locked'), 'reason' => 'step_up_locked'], 429, ['Retry-After' => (string) $retry]);
        }
        if ($twoFactor->isEnabled($user)) {
            $request->validate(['code' => ['required', 'string', 'max:32']]);
            $ok = $twoFactor->verify($user, (string) $request->input('code'));
            $ok && RecentStepUp::record($request->session(), $user, DownloadAdmission::GUARD);
            $field = 'code';
        } else {
            $request->validate(['password' => ['required', 'string']]);
            $ok = Hash::check((string) $request->input('password'), $user->getAuthPassword());
            $ok && RecentStepUp::recordPassword($request->session(), $user, DownloadAdmission::GUARD);
            $field = 'password';
        }
        if (! $ok) {
            $twoFactor->recordSensitiveFailure($user);

            return response()->json(['message' => __('companyExport.step_up_invalid'), 'errors' => [$field => [__('companyExport.step_up_invalid')]]], 422);
        }

        return $this->stepUpStatus($request);
    }

    public function ticket(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $export = CompanyDataExport::where('company_id', $company->id)->findOrFail($id); // another company's id → 404
        $wanted = $request->input('volume');
        if ($wanted !== null && ! is_string($wanted)) {
            return response()->json(['message' => __('companyExport.volume_invalid'), 'reason' => 'volume_invalid'], 422);
        }
        $session = $request->hasSession() ? $request->session() : null;
        $admission = DownloadAdmission::check($company, $request->user(), $export, $wanted, $session);
        if (! isset($admission['volume'])) {
            return response()->json(['message' => $admission['message'], 'reason' => $admission['reason']], $admission['status']);
        }
        $volume = DownloadAdmission::volumeKey($admission['volume']);
        [$token, $expires] = DownloadTickets::issue($export, $volume, (int) $request->user()->id, $session);
        DownloadAdmission::audit($company, $export, ['result' => 'requested', 'by_recipient' => ! $request->user()->isOwnerOf($company)]
            + ($admission['multi'] ? ['volume' => DownloadAdmission::auditVolume($admission['volume'])] : []), 'info');

        return response()->json(['ticket' => $token, 'csrf' => csrf_token(), 'expires_at' => $expires->toIso8601String(),
            'action' => '/api/company/data-exports/download?company_id='.$company->id], 201, ['Cache-Control' => 'no-store, private']);
    }

    public function consume(Request $request): Response
    {
        $company = $request->attributes->get('company');
        $ticket = $request->hasSession() ? DownloadTickets::consume((string) $request->input('ticket', ''), (int) $request->user()->id, (int) $company->id, $request->session()) : null;
        $export = $ticket ? CompanyDataExport::where('company_id', $company->id)->find($ticket->company_data_export_id) : null;
        if ($ticket === null || $export === null || (int) $export->attempt !== (int) $ticket->attempt) { // another attempt published since : this pass is void
            return response()->json(['message' => __('companyExport.ticket_invalid'), 'reason' => 'ticket_invalid'], 403, ['Cache-Control' => 'no-store, private']);
        }

        return VolumeStream::serve($company, $request->user(), $export, $ticket->volume, $request->session()); // the exact volume of the ticket
    }

    public function download(Request $request, int $id): Response
    {
        $company = $request->attributes->get('company');
        $export = CompanyDataExport::where('company_id', $company->id)->findOrFail($id);
        $wanted = $request->query('volume');
        if ($wanted !== null && ! is_string($wanted)) {
            return response()->json(['message' => __('companyExport.volume_invalid'), 'reason' => 'volume_invalid'], 422);
        }

        return VolumeStream::serve($company, $request->user(), $export, $wanted, $request->hasSession() ? $request->session() : null, $request->isMethod('HEAD'));
    }
}
