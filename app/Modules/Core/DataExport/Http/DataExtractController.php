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

    public function platformIndex(Request $request, int $id): JsonResponse
    {
        Company::findOrFail($id);

        return $this->page($request, CompanyDataExport::query()->where('company_id', $id), fn (CompanyDataExport $e) => DataExtractResource::make($e, 'platform'));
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

    /** the same visibility as the delivery list (ADR-846, ADR-966.23) */
    private function visible(Company $company, $user): Builder
    {
        $q = CompanyDataExport::query()->where('company_id', $company->id);

        return $user->isOwnerOf($company) ? $q : $q->where('recipient_user_id', $user->id)->where('origin', CompanyDataExport::ORIGIN_EXCEPTIONAL)
            ->whereIn('status', [...CompanyDataExport::AVAILABLE, CompanyDataExport::EXPIRED, CompanyDataExport::REVOKED]);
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
