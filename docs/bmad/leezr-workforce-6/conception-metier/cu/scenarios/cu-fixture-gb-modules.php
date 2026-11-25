<?php
// CU — RECIPE FIXTURE (clone only, OUTSIDE the product path) : the product refuses Workforce for a Market without validated
// referentials (decision kept, doc 40 RC) ; to exercise the UNIVERSAL CORE for a GB company, the activation rows
// (company module + activation reason) are written here directly. Never done by the product.
$c = \App\Core\Models\Company::query()->where('name', 'Universal Services Ltd')->firstOrFail();
foreach (['workforce', 'workforce_planning'] as $m) {
    \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $c->id, 'module_key' => $m], ['is_enabled_for_company' => true]);
    \App\Core\Modules\CompanyModuleActivationReason::query()->firstOrCreate(['company_id' => $c->id, 'module_key' => $m],
        ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
}
\App\Core\Modules\ModuleRegistry::clearCache();
echo json_encode(['company_id' => $c->id, 'active' => collect(['workforce', 'workforce_planning'])->mapWithKeys(fn ($m) => [$m => \App\Core\Modules\ModuleGate::isActive($c, $m)])])."\n";
