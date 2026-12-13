<?php

namespace App\Modules\Core\DataExport;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleGate;
use Illuminate\Validation\ValidationException;

/**
 * ADR-982 (P2-c, D1) — the modules a person may choose for a personalised archive. Read from the registry (every module
 * that declares datasets, active today or not : a deactivated module's data stays recoverable) and from the SAME exposure
 * policy the build applies to that person : a module whose every dataset is refused to them is shown unavailable, never
 * opened. Nothing here activates a module, bills anything or widens a right — a choice only narrows the archive.
 *
 *   state : active (in use today) | inactive (deactivated, it has an activation history : its data are kept) |
 *           never_used (never activated : nothing to extract)
 *   available : how many of its datasets this person would receive (0 = unavailable to them)
 */
final class ExtractSelection
{
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const NEVER_USED = 'never_used';

    /** @return list<array{key: string, state: string, available: int, total: int, selectable: bool}> */
    public static function modules(Company $company, User $user): array
    {
        $origin = $user->isOwnerOf($company) ? CompanyDataExport::ORIGIN_OWNER : CompanyDataExport::ORIGIN_MEMBER;
        $byModule = [];
        foreach (DataExtractRegistry::datasets() as $dataset) {
            $byModule[$dataset->module()][] = $dataset;
        }
        $known = CompanyModule::where('company_id', $company->id)->pluck('module_key')
            ->merge(CompanyModuleActivationReason::where('company_id', $company->id)->pluck('module_key'))->unique()->all();

        $out = [];
        foreach ($byModule as $key => $datasets) {
            $state = ModuleGate::isActive($company, $key) ? self::ACTIVE : (in_array($key, $known, true) ? self::INACTIVE : self::NEVER_USED);
            $available = count(array_filter($datasets, fn (DatasetDefinition $d) => ExposurePolicy::refusal($d, $company, $user, $origin) === null));
            $out[] = ['key' => $key, 'state' => $state, 'available' => $available, 'total' => count($datasets),
                'selectable' => $state !== self::NEVER_USED && $available > 0];
        }

        return $out;
    }

    /**
     * The selection to keep with the request : null for a complete archive, otherwise the chosen modules (sorted, unique),
     * each one selectable for this person — anything else is refused, never silently dropped.
     *
     * @param  list<string>|null  $modules
     * @return array{modules: list<string>}|null
     */
    public static function validated(Company $company, User $user, ?array $modules): ?array
    {
        if ($modules === null) {
            return null;
        }
        $modules = array_values(array_unique(array_map('strval', $modules)));
        sort($modules);
        if ($modules === []) {
            throw ValidationException::withMessages(['modules' => __('companyExport.selection_empty')]);
        }
        $selectable = array_column(array_filter(self::modules($company, $user), fn ($m) => $m['selectable']), 'key');
        if (array_diff($modules, $selectable) !== []) {
            throw ValidationException::withMessages(['modules' => __('companyExport.selection_unavailable')]);
        }

        return ['modules' => $modules];
    }

    /** whether a dataset is part of what was asked (a complete archive asks for everything) */
    public static function includes(?array $selection, DatasetDefinition $dataset): bool
    {
        return $selection === null || in_array($dataset->module(), $selection['modules'] ?? [], true);
    }
}
