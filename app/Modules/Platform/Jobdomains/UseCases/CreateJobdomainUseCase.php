<?php

namespace App\Modules\Platform\Jobdomains\UseCases;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainBaseline;

class CreateJobdomainUseCase
{
    public function execute(CreateJobdomainData $data): Jobdomain
    {
        if (!empty($data->defaultFields)) {
            JobdomainPresetValidator::validateDefaultFields($data->defaultFields);
        }

        // MF-4 (R-023, U-29) — a trade created in Platform starts from the universal baseline (legal identity, universal
        // fields, identity document, owner and manager) : its first company is usable at once, without sector proposals
        $baseline = JobdomainBaseline::definition();
        $jobdomain = Jobdomain::create([
            'key' => $data->key,
            'label' => $data->label,
            'description' => $data->description,
            'sector' => $data->sector,
            'is_active' => true,
            'default_modules' => $data->defaultModules,
            // the legal identity is Core's, whatever fields the trade lists
            'default_fields' => $data->defaultFields ? array_merge(\App\Core\Jobdomains\JobdomainRegistry::CORE_BILLING_FIELDS, array_values(array_filter($data->defaultFields, fn ($f) => ! in_array($f['code'], array_column(\App\Core\Jobdomains\JobdomainRegistry::CORE_BILLING_FIELDS, 'code'), true)))) : $baseline['default_fields'],
            'default_documents' => $baseline['default_documents'],
            'default_roles' => $baseline['default_roles'],
        ]);

        // MF-5 — its roles are proposed at once from what it starts with (owner, manager : administrative roles)
        app(\App\Modules\Platform\Jobdomains\JobdomainRoles::class)->backfill($jobdomain);

        $jobdomain->loadCount('companies');

        return $jobdomain;
    }
}
