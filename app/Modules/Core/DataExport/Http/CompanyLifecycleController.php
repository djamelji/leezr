<?php

namespace App\Modules\Core\DataExport\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\SubscriptionCanceller;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExposurePolicy;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\CompanyLifecycleReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-845 (Leezr 4.2 M8) — Company side of the end of relationship : where the company stands, its full data
 * exports (OWNER only, password re-confirmed to request ; temporary, audited download) and undoing a scheduled
 * cancellation. Cancelling itself stays the existing Billing endpoint (cancel-preview → cancel).
 */
class CompanyLifecycleController
{
    public function show(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $owner = $request->user()->isOwnerOf($company);

        return response()->json(CompanyLifecycleReadModel::for($company) + ['can_export' => $owner, 'exports' => $this->visibleExports($request, $owner)]);
    }

    /** ADR-966.23 — the archives delivered to the requester, without any billing data (no billing right needed) */
    public function deliveries(Request $request): JsonResponse
    {
        return response()->json(['exports' => $this->visibleExports($request, $request->user()->isOwnerOf($request->attributes->get('company')))]);
    }

    /** ADR-846 : the owner sees every export ; another member only the exceptional exports delivered to them */
    private function visibleExports(Request $request, bool $owner): array
    {
        return CompanyDataExport::newestFor($request->attributes->get('company')->id, 10,
            $owner ? null : fn ($q) => $q->where('recipient_user_id', $request->user()->id)->whereIn('status', [...CompanyDataExport::AVAILABLE, CompanyDataExport::EXPIRED, CompanyDataExport::REVOKED]),
            ['requester:id,first_name,last_name', 'recipient:id,first_name,last_name'])->map->summary()->all();
    }

    public function requestExport(Request $request, CompanyDataExportService $service): JsonResponse
    {
        $company = $request->attributes->get('company');
        abort_unless($request->user()->isOwnerOf($company), 403, __('companyExport.owner_only'));
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check((string) $request->input('password'), $request->user()->getAuthPassword())) {
            return response()->json(['message' => __('companyExport.password_invalid'), 'errors' => ['password' => [__('companyExport.password_invalid')]]], 422);
        }

        return response()->json(['export' => $service->request($company, $request->user())->summary()], 202);
    }

    public function download(Request $request, int $id)
    {
        $company = $request->attributes->get('company');
        $export = CompanyDataExport::where('company_id', $company->id)->findOrFail($id); // another company's id → 404
        abort_unless($export->isDeliveredTo($request->user(), $company), 403, __('companyExport.owner_only'));
        if (! $export->isDownloadable()) {
            return response()->json(['message' => __('companyExport.expired'), 'reason' => 'expired'], 410);
        }
        // ADR-974.4 (P1c-5.5) — which file : « volume » strictly validated (a number or « index »), looked up ONLY among the
        // files published by the attempt that published this export ; never a path, never another export's file. A single
        // volume export needs no parameter (the historical link) ; a multi-volume one requires it.
        $wanted = $request->query('volume');
        if ($wanted !== null && (! is_string($wanted) || ! preg_match('/^(index|[1-9][0-9]{0,3})$/', $wanted))) {
            return response()->json(['message' => __('companyExport.volume_invalid'), 'reason' => 'volume_invalid'], 422);
        }
        // P1b-7 (ADR-966.8, 966.10) : a guarded dataset delivered in this archive (confidential / sensitive, or requiring a
        // business permission) is re-checked for THIS person,
        // now — a policy closed or a right lost since the build refuses the download (fail closed if the dataset is gone)
        // P1c-1 (ADR-966.19) : an archive holding documents built before their provenance was enforced cannot be shown to
        // comply with the current rights — never downloaded again (a new archive is generated ; the old one is kept, untouched)
        if (\App\Modules\Core\DataExport\ArchiveConformity::provenanceUnproven($export->manifest ?? [])) { // ADR-966.25 : incomplete manifest too
            app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED, 'company_data_export', (string) $export->id, [
                'severity' => 'warning', 'metadata' => ['result' => 'refused_provenance'],
            ]);

            return response()->json(['message' => __('companyExport.regeneration_required'), 'reason' => 'regeneration_required'], 403);
        }
        $datasets = collect(DataExtractRegistry::datasets())->keyBy('key');
        foreach ([...$export->manifest['guarded_datasets'] ?? [], ...$export->manifest['exposed_datasets'] ?? []] as $key) { // exposed_datasets : DEV exports of 64f9d8bb
            $dataset = $datasets[$key] ?? null;
            $print = $export->manifest['self_scopes'][$key] ?? null; // ADR-966.13 : what was withheld for the holder must still be exactly that
            if ($dataset === null || ExposurePolicy::refusal($dataset, $company, $request->user()) !== null
                || ($print !== null && ExposurePolicy::selfFingerprint($dataset, $company, $request->user()->id) !== $print)) {
                app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED, 'company_data_export', (string) $export->id, [
                    'severity' => 'warning', 'metadata' => ['result' => 'refused_exposure', 'dataset' => $key],
                ]);

                return response()->json(['message' => __('companyExport.exposure_withdrawn'), 'reason' => 'exposure_withdrawn'], 403);
            }
        }
        if (\App\Modules\Core\DataExport\ArchiveConformity::documentsWithdrawn($company, $request->user(), $export->manifest ?? [])) { // ADR-966.25
            app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED, 'company_data_export', (string) $export->id, [
                'severity' => 'warning', 'metadata' => ['result' => 'refused_document'],
            ]);

            return response()->json(['message' => __('companyExport.exposure_withdrawn'), 'reason' => 'exposure_withdrawn'], 403);
        }
        // ADR-974.4 — resolved AFTER every check of the export itself (a refusal keeps its own reason)
        $published = $export->volumes()->get();
        $file = match (true) {
            $published->isEmpty() => $wanted === null ? (object) ['path' => $export->path, 'role' => 'data', 'number' => 1, 'size_bytes' => $export->size_bytes] : null, // before ADR-974.4
            $wanted === null => $published->count() === 1 ? $published->first() : false,
            $wanted === 'index' => $published->firstWhere('role', 'index'),
            default => $published->first(fn ($v) => $v->role === 'data' && $v->number === (int) $wanted),
        };
        if ($file === false) {
            return response()->json(['message' => __('companyExport.volume_required'), 'reason' => 'volume_required'], 422);
        }
        // a volume row is served only from this company's export area (defence in depth ; the historical path is the builder's own)
        abort_if($file === null || ($file instanceof \App\Core\DataExport\CompanyDataExportVolume && ! str_starts_with($file->path, 'company-exports/'.$company->id.'/')), 404);
        $multi = $published->count() > 1;
        $export->increment('download_count');
        $export->update(['downloaded_at' => now()]);
        app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED, 'company_data_export', (string) $export->id, [
            'severity' => 'warning', 'metadata' => ['result' => 'downloaded', 'size_bytes' => $file->size_bytes, 'status' => $export->status, 'origin' => $export->origin, 'by_recipient' => ! $request->user()->isOwnerOf($company)]
                + ($multi ? ['volume' => $file->role === 'index' ? 'index' : $file->number] : []), // ADR-974.4 : one audit per volume
        ]);
        $name = 'export-'.$company->slug.'-'.$export->created_at->format('Ymd')
            .($multi ? ($file->role === 'index' ? '-index' : sprintf('-volume-%03d', $file->number)) : '').'.zip';

        return Storage::disk($export->disk)->download($file->path, $name, ['Cache-Control' => 'no-store']);
    }

    public function undoCancel(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $subscription = SubscriptionCanceller::undoScheduled($company);
        if (! $subscription) {
            return response()->json(['message' => __('companyExport.no_scheduled_cancellation')], 422);
        }
        app(AuditLogger::class)->logCompany($company->id, AuditAction::CANCEL_UNDONE, 'subscription', (string) $subscription->id, [
            'diffBefore' => ['cancel_at_period_end' => true], 'diffAfter' => ['cancel_at_period_end' => false], 'metadata' => ['source' => 'company'],
        ]);

        return response()->json(CompanyLifecycleReadModel::for($company));
    }
}
