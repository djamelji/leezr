<?php

namespace App\Modules\Workforce\Contract;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;

/**
 * ADR-934 — the SMART CONTRACT of a job function : ONE template per function (common clauses + conditional clauses per
 * contract type, ConditionalClauses), published by Platform in the trade (JobDomain) and inherited by each company. For a
 * contract of an employee, this says : the function, the template to use (the company's own published personalisation of
 * it first, else the Platform version — a Platform update never overwrites the company's), the contract types the
 * template supports (the company chooses freely among them), why a type is not available (temporary work : the agency is
 * the employer — never presented as the company's contract), and what is missing before the document can be final.
 * No second generation engine : the existing template service, variables and generation are used.
 */
final class SmartContract
{
    /** the employment contract types Leezr can compose a document for (EmploymentContract::CONTRACT_TYPES minus freelance) */
    public const COMPOSABLE = ['cdi', 'cdd', 'stage', 'alternance'];

    /** what each type needs before the document is final (beyond the template's own variables) */
    public const REQUIRES = [
        'cdi' => ['contract.start_date'],
        'cdd' => ['contract.start_date', 'contract.end_date', 'contract.cdd_reason'],
        'stage' => ['contract.start_date', 'contract.end_date'],
        'alternance' => ['contract.start_date', 'contract.end_date'],
    ];

    public static function functionOf(EmploymentContract $contract): ?JobRole
    {
        $employee = $contract->employee;

        return $employee?->job_role_id ? JobRole::withoutGlobalScopes()->where('company_id', $contract->company_id)->find($employee->job_role_id) : null;
    }

    /**
     * The published Platform template of a job function in a trade (latest published version of its code) : the trade's
     * own template first ; else a COMMON template (no trade) explicitly associated with this trade role (MF-5 `serves`) —
     * one model serves several roles and trades without being duplicated.
     */
    public static function platformTemplate(string $jobdomainKey, string $functionKey, ?string $market = null): ?DocumentTemplate
    {
        $rows = DocumentTemplate::query()->whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->where('is_active', true)->get()
            ->filter(function (DocumentTemplate $t) use ($market) {
                $m = ContractTemplateService::attrs($t)['market_key'];

                return $m === null || $market === null || $m === $market;
            });

        return $rows->first(function (DocumentTemplate $t) use ($jobdomainKey, $functionKey) {
            $a = ContractTemplateService::attrs($t);

            return $a['jobdomain_key'] === $jobdomainKey && in_array($functionKey, $a['function_keys'], true);
        }) ?? $rows->first(function (DocumentTemplate $t) use ($jobdomainKey, $functionKey) {
            $a = ContractTemplateService::attrs($t);

            return $a['jobdomain_key'] === null && in_array($jobdomainKey.':'.$functionKey, $a['serves'], true);
        });
    }

    /** the template a company uses for a function : its own published personalisation of the Platform template, else it */
    public static function templateFor(Company $company, ?JobRole $role): ?array
    {
        // MF-5 — the company's explicit choice first (its own template, its personalised copy or a Platform one)
        if ($role?->contract_template_code) {
            return JobContractChoice::resolve($company, $role->contract_template_code);
        }
        if (! $role?->preset_item_key) {
            return null;
        }
        $platform = self::platformTemplate((string) $company->jobdomain_key, $role->preset_item_key, $company->market_key);
        if (! $platform) {
            return null;
        }
        $own = DocumentTemplate::query()->where('company_id', $company->id)->where('subject_type', ContractTemplateService::SUBJECT)
            ->where('code', $platform->code)->where('is_active', true)->orderByDesc('version')->first();
        $used = $own ?? $platform;

        return ['template' => $used, 'platform' => $platform, 'personalised' => $own !== null,
            // the company keeps its personalisation ; a newer Platform version is SAID, never applied over it
            'platform_newer' => $own !== null && (int) $own->platform_template_id !== (int) $platform->id];
    }

    /**
     * ADR-934.1 — what the hiring assistant needs BEFORE any contract exists : for a job function, its smart contract,
     * the contract types the company may choose (temporary work explained), what each type requires, and the function's
     * profile (category, coefficient) to prefill the contract.
     */
    public static function forFunction(Company $company, JobRole $role): array
    {
        $found = self::templateFor($company, $role);
        $a = $found ? ContractTemplateService::attrs($found['platform'] ?? $found['template']) : null;
        $options = collect([...self::COMPOSABLE, 'interim'])->map(fn ($t) => match (true) {
            $t === 'interim' => ['type' => $t, 'available' => false, 'reason' => 'interim_agency_employer'],
            ! $found => ['type' => $t, 'available' => false, 'reason' => 'no_template'],
            ! in_array($t, $a['contract_types'], true) => ['type' => $t, 'available' => false, 'reason' => 'not_in_template'],
            default => ['type' => $t, 'available' => true, 'reason' => null,
                'requires' => array_values(array_unique([...(self::REQUIRES[$t] ?? []), ...(array) ($a['requires'][$t] ?? [])]))],
        })->values()->all();

        return ['function' => ['id' => $role->id, 'title' => $role->title, 'key' => $role->preset_item_key],
            'profile' => array_intersect_key((array) ($role->metadata ?? []), array_flip(['category', 'coefficient', 'staff_group', 'sub_sector'])),
            'template' => $found ? ContractTemplateService::present($found['template']) + ['personalised' => $found['personalised'], 'platform_newer' => $found['platform_newer']] : null,
            'options' => $options];
    }

    /**
     * @return array{function: ?array, template: ?array, options: list<array{type: string, available: bool, reason: ?string}>, type: ?string, missing: list<string>, ready: bool}
     */
    public static function forContract(Company $company, EmploymentContract $contract, ?string $type = null): array
    {
        $role = self::functionOf($contract);
        $found = self::templateFor($company, $role);
        $supported = $found ? ContractTemplateService::attrs($found['platform'] ?? $found['template'])['contract_types'] : [];
        $options = [];
        foreach ([...self::COMPOSABLE, 'interim'] as $t) {
            $options[] = match (true) {
                $t === 'interim' => ['type' => $t, 'available' => false, 'reason' => 'interim_agency_employer'],
                ! $role => ['type' => $t, 'available' => false, 'reason' => 'no_function'],
                ! $found => ['type' => $t, 'available' => false, 'reason' => 'no_template'],
                ! in_array($t, $supported, true) => ['type' => $t, 'available' => false, 'reason' => 'not_in_template'],
                default => ['type' => $t, 'available' => true, 'reason' => null],
            };
        }
        $type ??= $contract->contract_type;
        $vars = DocumentVariableResolver::resolve('contract', (clone $contract)->forceFill(['contract_type' => $type]), $company); // never the stored record
        $required = [...(self::REQUIRES[$type] ?? []), ...(array) (($found ? ContractTemplateService::attrs($found['platform'] ?? $found['template'])['requires'] : [])[$type] ?? [])];
        $missing = array_values(array_filter(array_unique($required), fn ($k) => trim((string) ($vars[$k] ?? '')) === ''));
        $available = collect($options)->firstWhere('type', $type)['available'] ?? false;

        return [
            'function' => $role ? ['id' => $role->id, 'title' => $role->title, 'key' => $role->preset_item_key] : null,
            'template' => $found ? ContractTemplateService::present($found['template']) + ['personalised' => $found['personalised'], 'platform_newer' => $found['platform_newer']] : null,
            'options' => $options, 'type' => $type, 'missing' => $missing, 'ready' => $available && $missing === [],
        ];
    }
}
