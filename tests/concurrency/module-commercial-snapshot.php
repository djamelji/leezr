<?php
// ADR-962.42 — read-only snapshot of every consumer of ModuleDependencyResolver::commercialStatus. Run before and after a change :
// SNAP_OUT=/path/before.json DB_DATABASE=<clone> php artisan tinker --execute="require 'tests/concurrency/module-commercial-snapshot.php';" then diff the two JSON files.
// H5.2c-1 non-regression snapshot (read-only) : every consumer of ModuleDependencyResolver::commercialStatus
use App\Core\Modules\{ModuleRegistry, ModuleDependencyResolver, ModuleCatalogReadModel};
use App\Core\Plans\PlanRegistry; use App\Core\Models\Company; use App\Core\Jobdomains\Jobdomain;
$out = [];
$keys = array_keys(ModuleRegistry::forScope('company'));
foreach (PlanRegistry::keys() as $p) foreach ($keys as $k) $out['status'][$p][$k] = ModuleDependencyResolver::commercialStatus($k, $p);
$out['planCoverage'] = ModuleDependencyResolver::planCoverage();
foreach (Company::orderBy('id')->get() as $c) foreach (ModuleCatalogReadModel::forCompany($c) as $m)
  $out['company'][$c->id][$m['key']] = [$m['display_state'], $m['is_active'], $m['is_entitled'], $m['entitlement_source'], $m['purchasable'], $m['pricing_mode']];
foreach (Jobdomain::pluck('key') as $jd) foreach (PlanRegistry::keys() as $p) {
  $out['creation'][$jd][$p] = \App\Modules\Platform\Companies\Creation\PlatformCompanyCreationCatalog::modules($jd, $p);
  $out['classify'][$jd][$p] = \App\Core\Jobdomains\Modernization\VersionedCompanyInitializer::classifyModules($keys, $jd, $p);
}
file_put_contents(getenv('SNAP_OUT'), json_encode($out, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
echo "ok ", strlen(json_encode($out));
