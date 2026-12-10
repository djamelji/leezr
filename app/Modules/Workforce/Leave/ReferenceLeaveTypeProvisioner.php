<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Absences\AbsenceCategory;
use Database\Seeders\LeaveTypeSeeder;

/**
 * ADR-962.72 — provisions a company's reference absence types from its Market's VALIDATED `absence_type_catalog`
 * (published, legally reviewed, in force at the date). Owner's rule (ADR-962.71) : until such a version exists the coded
 * reference list keeps provisioning (fallback) ; the two are never merged, and a validated EMPTY catalog creates nothing.
 *
 * Guarantees (ADR-962.69 C1, ChatGPT review) :
 *  - only MISSING codes are created : an existing type (any origin, customised, archived) is never rewritten nor revived ;
 *  - no right is opened by the catalog : a paid leave inherits its entitlement from the validated Market rule (no figure
 *    coded) and acquires nothing while that rule is unusable ; a non-statutory monthly type waits for the Company
 *    (acquisition « to configure ») ; a type that applies only under an agreement is created DISABLED (the Company enables
 *    it once it checked it applies) ;
 *  - the provenance and the Market version actually used are recorded (origin market, reference_version_id).
 */
final class ReferenceLeaveTypeProvisioner
{
    private const ACCRUAL_MODES = ['monthly', 'annual', 'none', 'custom'];

    /** @return array{source: string, version_id: ?int, created: list<string>, invalid?: list<array>} */
    public function provision(int $companyId, string $marketKey): array
    {
        $catalog = self::validatedCatalog($marketKey);
        if ($catalog === null) {
            $before = LeaveType::withoutCompanyScope()->where('company_id', $companyId)->pluck('code')->all();
            LeaveTypeSeeder::seedForCompany($companyId, $marketKey);

            return ['source' => 'legacy_seed', 'version_id' => null,
                'created' => array_values(array_diff(LeaveType::withoutCompanyScope()->where('company_id', $companyId)->pluck('code')->all(), $before))];
        }
        $company = Company::withoutGlobalScopes()->find($companyId);
        $created = [];
        $invalid = [];
        foreach ($catalog['types'] as $n => $entry) {
            $code = (string) ($entry['code'] ?? '');
            // ADR-962.75 — an entry of a version published before the item validation is never created half-guessed : it is
            // skipped and SAID (result + log), the rest of the catalog provisions
            try {
                app(AbsenceTypeCatalogValidator::class)->validate(['types' => [$entry]]);
            } catch (\InvalidArgumentException $e) {
                $invalid[] = ['index' => $n + 1, 'code' => $code ?: null, 'reason' => $e->getMessage()];

                continue;
            }
            if ($code === '' || mb_strlen($code) > 50 || LeaveType::withoutCompanyScope()->where('company_id', $companyId)->where('code', $code)->exists()) {
                continue;
            }
            $this->createFromEntry($companyId, $marketKey, $entry, (int) $catalog['version_id'], $company);
            $created[] = $code;
        }

        if ($invalid !== []) {
            \Illuminate\Support\Facades\Log::warning('absence_type_catalog: invalid entries skipped', ['market' => $marketKey, 'version_id' => $catalog['version_id'], 'company_id' => $companyId, 'invalid' => $invalid]);
        }

        return ['source' => 'market', 'version_id' => $catalog['version_id'], 'created' => $created, 'invalid' => $invalid];
    }

    /** ADR-962.73 — also used by an explicit adoption of a new reference type */
    public function createFromEntry(int $companyId, string $marketKey, array $entry, int $versionId, ?Company $company = null): LeaveType
    {
        return LeaveType::withoutCompanyScope()->create($this->attributes($entry, $companyId, $marketKey, $versionId, $company ?? Company::withoutGlobalScopes()->find($companyId)));
    }

    /** The validated version in force today, or null (none, not validated yet, or only a future one). */
    public static function validatedCatalog(string $marketKey, ?string $date = null): ?array
    {
        $m = MarketRuleSet::applicable($marketKey, 'workforce', 'absence_type_catalog', $date ?? now()->toDateString());
        if (! $m || $m->effectiveReviewStatus() !== 'validated') {
            return null;
        }

        return ['version_id' => (int) $m->id, 'types' => array_values(array_filter((array) ($m->value['types'] ?? []), 'is_array'))];
    }

    private function attributes(array $e, int $companyId, string $marketKey, int $versionId, ?Company $company): array
    {
        $category = AbsenceCategory::tryFrom((string) ($e['category'] ?? ''))?->value;
        $accrual = in_array($e['accrual_mode'] ?? null, self::ACCRUAL_MODES, true) ? $e['accrual_mode'] : LeaveType::ACCRUAL_NONE;
        $basis = in_array($e['legal_basis'] ?? null, ['statutory', 'collective_agreement', 'company_policy'], true) ? $e['legal_basis'] : null;
        $applicability = in_array($e['applicability'] ?? null, ['always', 'if_agreement', 'optional'], true) ? $e['applicability'] : 'optional';
        $meta = ['origin' => 'market', 'reference_version_id' => $versionId, 'provenance' => 'inherited', 'legal_basis' => $basis, 'applicability' => $applicability];

        if ($accrual === LeaveType::ACCRUAL_MONTHLY) {
            $rule = $company && $category === 'paid_leave' && $basis === 'statutory' ? PaidLeaveRules::rule($company, null, now()->toDateString()) : null;
            if ($rule && $rule['usable'] && in_array($rule['basis'], PaidLeaveRules::BASES, true)) {
                $meta['paid_leave'] = ['basis' => $rule['basis'], 'entitlement' => 'inherited']; // the rule's figure, converted at each month
            } else {
                $meta['acquisition'] = ['status' => 'to_configure']; // nothing acquired until a usable rule / the Company's configuration
            }
        }

        return array_filter([
            'company_id' => $companyId,
            'code' => (string) $e['code'],
            'name' => mb_substr((string) ($e['name'] ?? $e['code']), 0, 100),
            'description' => isset($e['description']) ? mb_substr((string) $e['description'], 0, 500) : null,
            'category' => $category,
            'accrual_mode' => $accrual,
            'annual_entitlement_hundredths' => 0,
            'is_system' => true,
            'market_key' => $marketKey,
            'enabled' => $applicability !== 'if_agreement',
            'metadata' => $meta,
        ], fn ($v) => $v !== null);
    }
}
