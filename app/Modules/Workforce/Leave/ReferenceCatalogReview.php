<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use Illuminate\Support\Facades\DB;

/**
 * ADR-962.73 — what a VALIDATED Market absence catalog changes for a company, computed at READ time (nothing written by
 * reading) ; each change is decided explicitly by the Company and the decision is kept, bound to the code and the version
 * examined (company_modules.config_json of workforce_leave : `reference_review[code] = {version_id, decision, by, at}`),
 * so a kept configuration is not proposed again until a NEWER version changes something.
 *
 * Kinds : new (code missing), changed (descriptive and/or with consequences), removed (a Market type absent from the
 * version). Nothing is applied without adoption, even a descriptive change (ChatGPT review). An archive is proposed only
 * for a Market-provisioned type with no pending or future request and no ledger history ; otherwise the removal is said.
 */
final class ReferenceCatalogReview
{
    public const DESCRIPTIVE = ['name', 'description'];

    public const CONSEQUENCE = ['category', 'accrual_mode', 'legal_basis', 'applicability'];

    /** @return list<array{kind: string, code: string, type_id: ?int, name: string, version_id: int, changes: list<array>, can_adopt: bool}> */
    public function rows(Company $company): array
    {
        $catalog = $company->market_key ? ReferenceLeaveTypeProvisioner::validatedCatalog($company->market_key) : null;
        if ($catalog === null) {
            return [];
        }
        $version = (int) $catalog['version_id'];
        $decided = $this->decisions($company->id);
        $types = LeaveType::withoutCompanyScope()->where('company_id', $company->id)->get()->keyBy('code');
        $rows = [];
        foreach ($catalog['types'] as $e) {
            $code = (string) ($e['code'] ?? '');
            if ($code === '' || (($decided[$code]['version_id'] ?? null) === $version)) {
                continue;
            }
            $t = $types->get($code);
            if (! $t) {
                $rows[] = ['kind' => 'new', 'code' => $code, 'type_id' => null, 'name' => (string) ($e['name'] ?? $code), 'version_id' => $version,
                    'changes' => [], 'can_adopt' => true];

                continue;
            }
            if ($t->archived_at || (($t->metadata['reference_version_id'] ?? null) === $version)) {
                continue;
            }
            $changes = $this->diff($t, $e);
            if ($changes !== []) {
                $rows[] = ['kind' => 'changed', 'code' => $code, 'type_id' => (int) $t->id, 'name' => $t->name, 'version_id' => $version,
                    'origin' => $t->metadata['origin'] ?? null, 'changes' => $changes, 'can_adopt' => true];
            }
        }
        $codes = array_map(fn ($e) => (string) ($e['code'] ?? ''), $catalog['types']);
        $marketTypes = $types->filter(fn (LeaveType $t) => ! $t->archived_at && ($t->metadata['origin'] ?? null) === 'market' && ! in_array($t->code, $codes, true)
            && (($decided[$t->code]['version_id'] ?? null) !== $version));
        $blocked = $this->archiveBlocked($company->id, $marketTypes->pluck('id')->all());
        foreach ($marketTypes as $t) {
            $rows[] = ['kind' => 'removed', 'code' => $t->code, 'type_id' => (int) $t->id, 'name' => $t->name, 'version_id' => $version,
                'changes' => [], 'can_adopt' => ! in_array((int) $t->id, $blocked, true)];
        }

        return $rows;
    }

    /** Adopt (create / update / archive) or keep the current configuration, for the version examined. */
    public function decide(Company $company, string $code, int $versionId, string $decision, int $actorId): array
    {
        return DB::transaction(function () use ($company, $code, $versionId, $decision, $actorId) {
            // serialise the decisions of a company FIRST : a concurrent second decision waits, then finds this one recorded
            $cm = CompanyModule::query()->where('company_id', $company->id)->where('module_key', 'workforce_leave')->lockForUpdate()->first();
            $row = collect($this->rows($company))->firstWhere('code', $code);
            if (! $row || $row['version_id'] !== $versionId) {
                throw new \DomainException(__('leave_reference.obsolete'));
            }
            if ($decision === 'adopt') {
                if (! $row['can_adopt']) {
                    throw new \DomainException(__('leave_reference.cannot_archive'));
                }
                $this->adopt($company, $row);
            }
            if ($cm) {
                $cfg = (array) ($cm->config_json ?? []);
                $cfg['reference_review'][$code] = ['version_id' => $versionId, 'decision' => $decision === 'adopt' ? 'adopted' : 'kept', 'by' => $actorId, 'at' => now()->toIso8601String()];
                $cm->forceFill(['config_json' => $cfg])->save();
            }
            app(AuditLogger::class)->logCompany($company->id, 'leave_type.reference_'.($decision === 'adopt' ? 'adopted' : 'kept'), 'leave_type', (string) ($row['type_id'] ?? $code),
                ['actorId' => $actorId, 'diffAfter' => ['code' => $code, 'kind' => $row['kind'], 'version_id' => $versionId, 'changes' => $row['changes']]]);

            return $row;
        });
    }

    private function adopt(Company $company, array $row): void
    {
        $entry = collect(ReferenceLeaveTypeProvisioner::validatedCatalog($company->market_key)['types'])->firstWhere('code', $row['code']);
        if ($row['kind'] === 'new') {
            app(ReferenceLeaveTypeProvisioner::class)->createFromEntry($company->id, $company->market_key, $entry, $row['version_id']);

            return;
        }
        $t = LeaveType::withoutCompanyScope()->lockForUpdate()->findOrFail($row['type_id']);
        if ($row['kind'] === 'removed') {
            $t->update(['archived_at' => now(), 'enabled' => false]); // history, documents, balances and ledger untouched

            return;
        }
        $meta = (array) ($t->metadata ?? []);
        $update = [];
        foreach ($row['changes'] as $c) {
            if (in_array($c['field'], ['legal_basis', 'applicability'], true)) {
                $meta[$c['field']] = $c['proposed'];
            } else {
                $update[$c['field']] = $c['proposed'];
            }
        }
        // a type that becomes monthly acquires nothing until configured (never a right opened by a reference)
        if (($update['accrual_mode'] ?? null) === LeaveType::ACCRUAL_MONTHLY && ! isset($meta['paid_leave'])) {
            $meta['acquisition'] = ['status' => 'to_configure'];
        }
        $meta = array_merge($meta, ['origin' => 'market', 'reference_version_id' => $row['version_id'], 'provenance' => 'inherited']);
        $t->forceFill($update + ['metadata' => $meta])->save();
    }

    private function diff(LeaveType $t, array $e): array
    {
        $meta = (array) ($t->metadata ?? []);
        $current = ['name' => $t->name, 'description' => $t->description, 'category' => $t->category, 'accrual_mode' => $t->accrual_mode,
            'legal_basis' => $meta['legal_basis'] ?? null, 'applicability' => $meta['applicability'] ?? null];
        $isMarket = ($meta['origin'] ?? null) === 'market';
        $out = [];
        foreach (array_merge(self::DESCRIPTIVE, self::CONSEQUENCE) as $f) {
            $proposed = $e[$f] ?? null;
            // an unknown current value of a type not provisioned from the Market is not « a change » (the policy review
            // proposes it) ; a proposed null never erases a value
            if ($proposed === null || (! $isMarket && $current[$f] === null) || $current[$f] === $proposed) {
                continue;
            }
            $out[] = ['field' => $f, 'current' => $current[$f], 'proposed' => $proposed, 'consequence' => in_array($f, self::CONSEQUENCE, true)];
        }

        return $out;
    }

    /** types that cannot be archived : a pending or future request, or any ledger history (balances are never erased) */
    private function archiveBlocked(int $companyId, array $typeIds): array
    {
        if ($typeIds === []) {
            return [];
        }
        $requests = LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('leave_type_id', $typeIds)
            ->where(fn ($q) => $q->whereIn('status', [LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_DRAFT])
                ->orWhere(fn ($q) => $q->where('status', LeaveRequest::STATUS_APPROVED)->whereDate('date_to', '>=', now()->toDateString())))
            ->distinct()->pluck('leave_type_id')->all();
        $ledger = LeaveLedgerEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('leave_type_id', $typeIds)->distinct()->pluck('leave_type_id')->all();

        return array_map('intval', array_unique(array_merge($requests, $ledger)));
    }

    private function decisions(int $companyId): array
    {
        $cfg = CompanyModule::query()->where('company_id', $companyId)->where('module_key', 'workforce_leave')->value('config_json');
        $cfg = is_string($cfg) ? json_decode($cfg, true) : $cfg;

        return (array) (($cfg ?? [])['reference_review'] ?? []);
    }
}
