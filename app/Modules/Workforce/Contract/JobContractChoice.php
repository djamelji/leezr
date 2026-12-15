<?php

namespace App\Modules\Workforce\Contract;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentTemplate;
use App\Core\Models\Company;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * MF-5 — the contract template a company chooses for one of its job roles. Chosen by template CODE : every version of
 * the template serves the role, and a company's personalised copy (same code) is used over the Platform one. Without a
 * choice, the trade's association applies (SmartContract::platformTemplate). Only a template with a published version
 * can be chosen ; the generated contracts already signed are never touched.
 */
final class JobContractChoice
{
    /** the template in use for this code : the company's latest published version, else the Platform's */
    public static function resolve(Company $company, string $code): ?array
    {
        $own = self::published($company)->where('company_id', $company->id)->where('code', $code)->sortByDesc('version')->first();
        $platform = self::published($company)->whereNull('company_id')->where('code', $code)->sortByDesc('version')->first();
        if (! $own && ! $platform) {
            return null;
        }

        return ['template' => $own ?? $platform, 'platform' => $platform, 'personalised' => $own !== null && $platform !== null,
            'platform_newer' => $own !== null && $platform !== null && (int) $own->platform_template_id !== (int) $platform->id];
    }

    /** the templates the company may choose : one per code, with a published version (its own or a compatible Platform one) */
    public static function options(Company $company): array
    {
        return self::published($company)->groupBy('code')->map(function (Collection $versions, string $code) use ($company) {
            $own = $versions->where('company_id', $company->id)->sortByDesc('version')->first();
            $used = $own ?? $versions->sortByDesc('version')->first();

            return ['code' => $code, 'name' => $used->name, 'own' => $own !== null,
                'contract_types' => ContractTemplateService::attrs($used)['contract_types']];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    public static function choose(Company $company, int $jobRoleId, ?string $code, int $actorId): void
    {
        $role = JobRole::withoutCompanyScope()->where('company_id', $company->id)->findOrFail($jobRoleId);
        if ($code !== null && ! collect(self::options($company))->contains('code', $code)) {
            throw ValidationException::withMessages(['code' => __('This contract template is not published for your company.')]);
        }
        $before = $role->contract_template_code;
        $role->forceFill(['contract_template_code' => $code])->save();

        app(AuditLogger::class)->logCompany(
            companyId: $company->id, action: 'job_role.contract_template_chosen', targetType: 'job_role', targetId: (string) $role->id,
            options: ['metadata' => ['category' => 'workforce.contract', 'actor_id' => $actorId, 'from' => $before, 'to' => $code]],
        );
    }

    /** published contract templates the company can use : its own, and the Platform ones of its market and trade */
    private static function published(Company $company): Collection
    {
        return DocumentTemplate::query()->where('subject_type', ContractTemplateService::SUBJECT)->where('is_active', true)->whereNotNull('code')
            ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $company->id))->get()
            ->filter(function (DocumentTemplate $t) use ($company) {
                if ($t->company_id !== null) {
                    return true;
                }
                $a = ContractTemplateService::attrs($t);

                return ($a['market_key'] === null || $company->market_key === null || $a['market_key'] === $company->market_key)
                    && ($a['jobdomain_key'] === null || $a['jobdomain_key'] === $company->jobdomain_key);
            });
    }
}
