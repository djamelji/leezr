<?php

namespace App\Modules\Core\DataExport\Http;

use App\Core\Audit\CompanyAuditLog;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Models\Company;
use App\Modules\Core\DataExport\Contract\DataExtractResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-974.8 (P1c-5.9) — the P2 read contract of extractions (version 1), backend only :
 *   GET /company/data-extracts            paginated ; the owner sees the company's, any other member ONLY the exceptional
 *   GET /company/data-extracts/{id}       extractions delivered to them (no billing right needed, never another's)
 *   GET /platform/companies/{id}/data-extracts[/{exportId}]   read-only metadata, never a download (ADR-846) ; the detail
 *                                         carries the extraction's audit trail (what happened, never a person's data)
 * P2 (additive, same resource) :
 *   POST /company/data-extracts           the owner, or a member holding `data_extract.request` (for themselves : their own
 *                                         business permissions decide the content), after a recent strong authentication
 *   POST /company/data-extracts/{id}/revoke   the owner or `data_extract.supervise` : withdraws an available archive
 * Visibility : the owner and `data_extract.supervise` see every extraction of the company (metadata ; downloading stays
 * the recipient's alone), a member their own requests and the exceptional extractions delivered to them.
 */
class DataExtractController
{
    private const PER_PAGE = 20;

    private const MAX_PER_PAGE = 50;

    public function companyIndex(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();

        return $this->page($request, $this->visible($company, $user),
            fn (CompanyDataExport $e) => DataExtractResource::make($e, 'company', $company, $user, full: false));
    }

    public function companyShow(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        $e = $this->visible($company, $user)->whereKey($id)->with(['requester:id,first_name,last_name', 'recipient:id,first_name,last_name'])->first();
        abort_if($e === null, 404); // never tells whether another person's extraction exists

        return response()->json(['data' => DataExtractResource::make($e, 'company', $company, $user)], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * ADR-982 (P2-c) — the modules this person may choose for a personalised archive : state (active / deactivated with
     * its history / never used) and how many of its datasets they would receive. Counts and module keys only : never a
     * dataset's name, never a figure about the data itself.
     */
    public function companyOptions(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        abort_unless($user->hasCompanyPermission($company, CompanyDataExport::PERMISSION_REQUEST), 403, __('access.permission_required'));

        return response()->json(['data' => \App\Modules\Core\DataExport\ExtractSelection::modules($company, $user)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function companyStore(Request $request, \App\Modules\Core\DataExport\CompanyDataExportService $service): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        abort_unless($user->hasCompanyPermission($company, CompanyDataExport::PERMISSION_REQUEST), 403, __('access.permission_required'));
        // ADR-846 : a suspended company recovers its data through its owner (or a designated recipient) only — a member's
        // own request is an ordinary feature, closed like the others while suspended
        abort_if($company->isSuspended() && ! $user->isOwnerOf($company), 403, __('companyExport.suspended_owner_only'));
        $admission = \App\Modules\Core\DataExport\Download\DownloadAdmission::class;
        if (! \App\Core\Auth\RecentStepUp::holds($request->session(), $user, $admission::GUARD, $admission::FACTORS)) {
            return response()->json(['message' => __('companyExport.step_up_required_request'), 'reason' => 'step_up_required'], 403);
        }
        $request->validate(['modules' => ['sometimes', 'nullable', 'array', 'max:100'], 'modules.*' => ['string', 'max:64']]);
        $selection = \App\Modules\Core\DataExport\ExtractSelection::validated($company, $user, $request->has('modules') ? $request->input('modules') : null);
        $export = $service->request($company, $user, $selection)->load(['requester:id,first_name,last_name', 'recipient:id,first_name,last_name']);

        return response()->json(['data' => DataExtractResource::make($export, 'company', $company, $user)], 202);
    }

    public function companyRevoke(Request $request, int $id, \App\Modules\Core\DataExport\CompanyDataExportService $service): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        abort_unless(self::supervises($company, $user), 403, __('access.permission_required'));
        $export = CompanyDataExport::query()->where('company_id', $company->id)->whereKey($id)->first();
        abort_if($export === null, 404);
        if (! in_array($export->status, CompanyDataExport::AVAILABLE, true)) {
            return response()->json(['message' => __('companyExport.revoke_unavailable'), 'reason' => 'not_available'], 409);
        }
        $service->revoke($export);
        app(\App\Core\Audit\AuditLogger::class)->logCompany($company->id, \App\Core\Audit\AuditAction::COMPANY_DATA_EXPORT_REVOKED, 'company_data_export', (string) $export->id, [
            'severity' => 'warning', 'metadata' => ['result' => 'revoked', 'by' => 'company'],
        ]);
        $export = $export->fresh(['requester:id,first_name,last_name', 'recipient:id,first_name,last_name']);

        return response()->json(['data' => DataExtractResource::make($export, 'company', $company, $user)]);
    }

    /** the owner, or a member holding `data_extract.supervise` (never a download right) */
    public static function supervises(Company $company, $user): bool
    {
        return $user->hasCompanyPermission($company, CompanyDataExport::PERMISSION_SUPERVISE);
    }

    public function platformIndex(Request $request, int $id): JsonResponse
    {
        Company::findOrFail($id);

        return $this->page($request, CompanyDataExport::query()->where('company_id', $id), fn (CompanyDataExport $e) => DataExtractResource::make($e, 'platform'));
    }

    /**
     * ADR-982 (P2-b, D3) — every company's extractions, read-only : metadata only (the same platform audience as a company's
     * tab : never the archive, never what a request contains), filtered by company, state, origin and request period.
     * The states are the ones shown : « preparing » groups the background ones ; « ready » is an archive not yet expired
     * (one whose provenance is unproven still shows « to be redone » on its row) ; « expired » includes an archive whose
     * date has passed before the sweep marked it.
     */
    public function platformAll(Request $request): JsonResponse
    {
        $f = $request->validate([
            'company_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'state' => ['sometimes', 'nullable', 'string', 'in:preparing,awaiting_approval,ready,expired,failed,rejected,revoked'],
            'origin' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', [CompanyDataExport::ORIGIN_OWNER, CompanyDataExport::ORIGIN_MEMBER, CompanyDataExport::ORIGIN_EXCEPTIONAL])],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $q = CompanyDataExport::query();
        if (! empty($f['company_id'])) {
            $q->where('company_id', (int) $f['company_id']);
        }
        if (! empty($f['origin'])) {
            $q->where('origin', $f['origin']);
        }
        if (! empty($f['from'])) {
            $q->where('created_at', '>=', \Illuminate\Support\Carbon::parse($f['from'])->startOfDay());
        }
        if (! empty($f['to'])) {
            $q->where('created_at', '<=', \Illuminate\Support\Carbon::parse($f['to'])->endOfDay());
        }
        match ($f['state'] ?? null) {
            'preparing' => $q->whereIn('status', CompanyDataExport::IN_PROGRESS),
            'ready' => $q->whereIn('status', CompanyDataExport::AVAILABLE)->where('expires_at', '>', now()),
            'expired' => $q->where(fn (Builder $w) => $w->where('status', CompanyDataExport::EXPIRED)
                ->orWhere(fn (Builder $a) => $a->whereIn('status', CompanyDataExport::AVAILABLE)->where(fn (Builder $d) => $d->whereNull('expires_at')->orWhere('expires_at', '<=', now())))),
            null => null,
            default => $q->where('status', $f['state']),
        };

        return $this->page($request, $q, function (CompanyDataExport $e) {
            $name = Company::whereKey($e->company_id)->value('name');

            return DataExtractResource::make($e, 'platform') + ['company' => ['id' => $e->company_id, 'name' => $name]];
        });
    }

    public function platformShow(int $id, int $exportId): JsonResponse
    {
        $e = CompanyDataExport::query()->where('company_id', $id)->whereKey($exportId)->with(['requester:id,first_name,last_name', 'recipient:id,first_name,last_name'])->firstOrFail();
        $history = CompanyAuditLog::query()->where('company_id', $id)->where('target_id', (string) $e->id)->where('action', 'like', 'company_export.%')
            ->orderBy('created_at')->orderBy('id')->limit(500)->get(['action', 'actor_type', 'severity', 'metadata', 'created_at'])
            ->map(fn ($a) => ['action' => $a->action, 'actor_type' => $a->actor_type, 'severity' => $a->severity, 'at' => $a->created_at?->toIso8601String(),
                'result' => $a->metadata['result'] ?? null, 'volume' => $a->metadata['volume'] ?? null])->all();

        return response()->json(['data' => DataExtractResource::make($e, 'platform') + ['history' => $history]], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * ADR-846, ADR-966.23, P2 : the owner and a supervisor see every extraction ; any other member their own requests (while
     * they hold the right to request) and the exceptional extractions delivered to them
     */
    private function visible(Company $company, $user): Builder
    {
        $q = CompanyDataExport::query()->where('company_id', $company->id);
        if (self::supervises($company, $user)) {
            return $q;
        }
        $requests = $user->hasCompanyPermission($company, CompanyDataExport::PERMISSION_REQUEST);

        return $q->where(fn (Builder $w) => $w
            ->where(fn (Builder $d) => $d->where('recipient_user_id', $user->id)->where('origin', CompanyDataExport::ORIGIN_EXCEPTIONAL)
                ->whereIn('status', [...CompanyDataExport::AVAILABLE, CompanyDataExport::EXPIRED, CompanyDataExport::REVOKED]))
            ->when($requests, fn (Builder $o) => $o->orWhere(fn (Builder $m) => $m->where('requested_by_user_id', $user->id)->where('origin', CompanyDataExport::ORIGIN_MEMBER))));
    }

    /** newest first ; only the ids are sorted by the database (ADR-969.13 : never ORDER BY over whole rows with their manifest) */
    private function page(Request $request, Builder $q, callable $present): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE]]);
        $perPage = (int) ($validated['per_page'] ?? self::PER_PAGE);
        $page = (int) ($validated['page'] ?? 1);
        $total = (clone $q)->count();
        $ids = (clone $q)->orderByDesc('id')->forPage($page, $perPage)->pluck('id');
        // one row at a time : a large archive's manifest weighs megabytes once decoded (bench L : ~15 MB per entry), so
        // the page never holds more than one of them
        $data = [];
        foreach ($ids as $id) {
            $row = CompanyDataExport::with(['requester:id,first_name,last_name', 'recipient:id,first_name,last_name'])->find($id);
            if ($row !== null) {
                $data[] = $present($row);
            }
            unset($row);
        }

        return response()->json([
            'contract_version' => DataExtractResource::VERSION,
            'data' => $data,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }
}
