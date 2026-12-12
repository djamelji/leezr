<?php

namespace Tests\Feature;

use App\Core\Modules\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verification: frontend page↔module alignment.
 *
 * Ensures:
 *   - Every company module page declares meta.module matching the backend manifest
 *   - Every platform page with a permission uses a permission declared in a module
 *   - All module routeNames correspond to existing page files
 */
class PageModuleAlignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
    }

    /**
     * Every company module page that is module-gated on the backend
     * should declare meta.module in its Vue file.
     */
    public function test_company_module_pages_declare_meta_module(): void
    {
        $companyModules = ModuleRegistry::forScope('company');
        $missing = [];

        foreach ($companyModules as $key => $manifest) {
            foreach ($manifest->capabilities->routeNames as $routeName) {
                $pagePath = $this->routeNameToPagePath($routeName, 'company');

                if (!$pagePath || !file_exists($pagePath)) {
                    continue; // Page might not exist yet (stub modules)
                }

                $content = file_get_contents($pagePath);

                // Check if the page declares meta.module matching this module key
                if (!str_contains($content, "module: '{$key}'") && !str_contains($content, "module: \"{$key}\"")) {
                    $missing[] = "{$routeName} ({$pagePath}) should declare meta.module: '{$key}'";
                }
            }
        }

        $this->assertEmpty(
            $missing,
            "Company module pages missing meta.module declaration:\n" . implode("\n", $missing),
        );
    }

    /**
     * Every admin module page that is module-gated on the backend
     * should declare meta.module in its Vue file.
     */
    public function test_admin_module_pages_declare_meta_module(): void
    {
        $adminModules = ModuleRegistry::forScope('admin');
        $missing = [];

        // Modules that piggyback on a shared tab page owned by another module — ADR-380
        // ADR-462: Nav refactoring 25→8 hubs — absorbed modules share hub routes
        $sharedTabModules = [
            'platform.roles',        // Tab on Access page (owned by platform.users)
            'platform.translations', // Tab on International page (owned by platform.markets)
            'platform.audit',        // Tabs on Access + Supervision pages (no own page) — ADR-381
            'platform.ai',           // Absorbed into Operations hub
            'platform.jobdomains',   // Absorbed into Catalog hub
            'platform.fields',       // Absorbed into Catalog hub
            'platform.automations',  // Absorbed into Operations hub
            'platform.documents',    // Absorbed into Catalog hub
            'platform.notifications',// Absorbed into Messaging hub
            'platform.documentation',// Absorbed into Communications hub
            'platform.realtime',     // Absorbed into Operations hub
            // platform.alerts is the owner of the Operations hub navItem
            'platform.security',     // Absorbed into Operations hub
            'platform.activity',     // Absorbed into Dashboard hub
            'platform.markets',      // Absorbed into Settings hub
            // platform.support owns the Communications hub navItem
            'platform.plans',        // Absorbed into Catalog hub
        ];

        foreach ($adminModules as $key => $manifest) {
            if (in_array($key, $sharedTabModules, true)) {
                continue;
            }

            foreach ($manifest->capabilities->routeNames as $routeName) {
                $pagePath = $this->routeNameToPagePath($routeName, 'admin');

                if (!$pagePath || !file_exists($pagePath)) {
                    continue; // Page might not exist yet
                }

                $content = file_get_contents($pagePath);

                if (!str_contains($content, "module: '{$key}'") && !str_contains($content, "module: \"{$key}\"")) {
                    $missing[] = "{$routeName} ({$pagePath}) should declare meta.module: '{$key}'";
                }
            }
        }

        $this->assertEmpty(
            $missing,
            "Admin module pages missing meta.module declaration:\n" . implode("\n", $missing),
        );
    }

    /**
     * Every platform module permission must be declared in a module manifest.
     */
    public function test_platform_page_permissions_are_declared_in_modules(): void
    {
        // Collect all declared permissions from platform modules
        $declaredPermissions = [];

        foreach (ModuleRegistry::forScope('admin') as $key => $manifest) {
            foreach ($manifest->permissions as $perm) {
                $declaredPermissions[] = $perm['key'];
            }
        }

        // Scan platform page files for permission declarations
        $platformPages = glob(base_path('resources/js/pages/platform/**/*.vue'));
        $platformPagesFlat = glob(base_path('resources/js/pages/platform/*.vue'));
        $allPages = array_merge($platformPages ?: [], $platformPagesFlat ?: []);

        $violations = [];

        foreach ($allPages as $file) {
            $content = file_get_contents($file);

            if (preg_match("/permission:\s*['\"]([^'\"]+)['\"]/", $content, $match)) {
                $permission = $match[1];

                if (!in_array($permission, $declaredPermissions, true)) {
                    $violations[] = basename($file) . " uses permission '{$permission}' which is not declared in any platform module";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Platform pages reference undeclared permissions:\n" . implode("\n", $violations),
        );
    }

    /**
     * Module routeNames should correspond to actual page files.
     */
    public function test_module_route_names_have_corresponding_pages(): void
    {
        $orphanRoutes = [];

        foreach (ModuleRegistry::definitions() as $key => $manifest) {
            $scope = $manifest->scope;

            foreach ($manifest->capabilities->routeNames as $routeName) {
                $pagePath = $this->routeNameToPagePath($routeName, $scope);

                if (!$pagePath) {
                    $orphanRoutes[] = "{$key}: routeName '{$routeName}' could not be resolved to a page path";
                    continue;
                }

                // Route absorbed into a hub tab — no standalone page needed (ADR-462)
                if ($pagePath === '__absorbed__') {
                    continue;
                }

                if (!file_exists($pagePath)) {
                    $orphanRoutes[] = "{$key}: routeName '{$routeName}' → expected page at {$pagePath} but file not found";
                }
            }
        }

        $this->assertEmpty(
            $orphanRoutes,
            "Module routeNames without corresponding page files:\n" . implode("\n", $orphanRoutes),
        );
    }

    /**
     * Convert a route name to an expected page file path.
     *
     * Convention: unplugin-vue-router generates route names from file paths.
     * Example: 'platform-companies' → resources/js/pages/platform/companies/index.vue
     *          'platform-companies-id' → resources/js/pages/platform/companies/[id].vue
     *          'company-shipments' → resources/js/pages/company/shipments/index.vue
     */
    private function routeNameToPagePath(string $routeName, string $scope): ?string
    {
        $base = base_path('resources/js/pages');

        // Map of known route name → file path overrides (non-standard naming)
        $overrides = [
            'platform' => $base . '/platform/index.vue',
            'platform-settings-tab' => $base . '/platform/settings/[tab].vue',
            'platform-access-tab' => $base . '/platform/access/[tab].vue',
            'platform-companies' => $base . '/platform/companies/index.vue',
            'platform-markets-key' => $base . '/platform/markets/[key].vue',
            'platform-modules-key' => $base . '/platform/modules/[key]/[[tab]].vue', // ADR-821
            'platform-plans-key' => $base . '/platform/plans/[key].vue',
            'platform-companies-id' => $base . '/platform/companies/[id]/[[tab]].vue', // ADR-820 : onglet dans le chemin (nom conservé)
            'company-workforce-referrals' => $base . '/company/workforce/referrals/[[tab]].vue', // ADR-820
            'company-workforce-discipline' => $base . '/company/workforce/discipline/[[tab]].vue', // ADR-962.81
            'company-workforce-time' => $base . '/company/workforce/time/[[tab]].vue', // ADR-820
            'company-workforce-payroll' => $base . '/company/workforce/payroll/[[tab]].vue', // ADR-820
            'company-workforce-leave' => $base . '/company/workforce/leave/[[tab]].vue', // ADR-820
            'company-workforce-organization-positions-id' => $base . '/company/workforce/organization/positions/[id]/[[tab]].vue', // ADR-820
            'platform-jobdomains-id' => $base . '/platform/jobdomains/[id]/index.vue',
            'platform-jobdomains-id-tab' => $base . '/platform/jobdomains/[id]/[tab].vue', // ADR-820
            // W-HYGIENE-GOV : noms composés (répertoire `organization-presets`) — pages réelles présentes (ADR-638 W-E2).
            'platform-organization-presets' => $base . '/platform/organization-presets/index.vue',
            'platform-organization-presets-id' => $base . '/platform/organization-presets/[id].vue',
            // W-CONTRACT-3B : nom composé `contract-templates` (page réelle présente).
            'platform-contract-templates' => $base . '/platform/contract-templates/index.vue',
            'platform-documents-id' => $base . '/platform/documents/[id].vue',
            'platform-users-id' => $base . '/platform/users/[id].vue',
            'platform-live-cockpit-overview' => $base . '/platform/live-cockpit/overview.vue', // ADR-967.9 (LC-1.3) : clean URLs
            'platform-live-cockpit-devices' => $base . '/platform/live-cockpit/devices/index.vue',
            'platform-live-cockpit-devices-id' => $base . '/platform/live-cockpit/devices/[id]/index.vue',
            'platform-live-cockpit-devices-id-content' => $base . '/platform/live-cockpit/devices/[id]/content.vue',
            'platform-live-cockpit-devices-pair' => $base . '/platform/live-cockpit/devices/pair.vue',
            'platform-live-cockpit-metrics' => $base . '/platform/live-cockpit/metrics.vue', // ADR-967.6
            'company-shipments' => $base . '/company/shipments/index.vue',
            'company-shipments-create' => $base . '/company/shipments/create.vue',
            'company-shipments-id' => $base . '/company/shipments/[id].vue',
            'company-my-deliveries' => $base . '/company/my-deliveries/index.vue',
            'company-my-deliveries-id' => $base . '/company/my-deliveries/[id].vue',
            'company-members-id' => $base . '/company/members/[id].vue',
            'company-modules' => $base . '/company/modules/index.vue',
            'platform-billing-tab' => $base . '/platform/billing/[tab].vue',
            'platform-billing-invoices-id' => $base . '/platform/billing/invoices/[id].vue',
            'company-billing-tab' => $base . '/company/billing/[tab].vue',
            'company-roles' => $base . '/company/roles.vue',
            'company-profile-tab' => $base . '/company/profile/[tab].vue',
            'company-documents-tab' => $base . '/company/documents/[tab].vue',
            'platform-support-id' => $base . '/platform/support/[id].vue',
            'company-support-id' => $base . '/company/support/[id].vue',
            'company-workflows' => $base . '/company/workflows/index.vue',
            'company-workflows-id' => $base . '/company/workflows/[id].vue',
            'company-documentation-slug' => $base . '/company/documentation/[slug].vue',
            'company-documentation-article' => null, // article view is inline via _ArticleView.vue sub-component
            'platform-documentation-slug' => $base . '/platform/documentation/[slug].vue',
            'platform-account-tab' => $base . '/platform/account/[tab].vue',
            'platform-email-inbox-id' => $base . '/platform/email/inbox/[id].vue',
            // Hub routes (ADR-462: nav refactoring 25→8)
            'platform-dashboard-tab' => $base . '/platform/dashboard/[tab].vue',
            'platform-operations-tab' => $base . '/platform/operations/[tab].vue',
            'platform-catalog-tab' => $base . '/platform/catalog/[tab].vue',
            'platform-messaging-tab' => $base . '/platform/messaging/[tab].vue',
            'platform-communications-tab' => $base . '/platform/communications/[tab].vue',
            // Old standalone routes absorbed into hubs — pages deleted, served by hub tabs (ADR-462)
            'platform-system-health' => '__absorbed__',
            'platform-onboarding-funnel' => '__absorbed__',
            'platform-usage-monitoring' => '__absorbed__',
            'platform-feature-flags' => '__absorbed__',
            'platform-ai-tab' => '__absorbed__',
            'platform-international-tab' => '__absorbed__',
            'platform-email-tab' => '__absorbed__',
            'platform-support' => '__absorbed__',
            'platform-automations' => '__absorbed__',
            'platform-notifications' => '__absorbed__',
            'platform-modules' => '__absorbed__',
            'platform-jobdomains' => '__absorbed__',
            'platform-fields' => '__absorbed__',
            'platform-documents' => '__absorbed__',
            'platform-alerts' => '__absorbed__',
            'platform-realtime' => '__absorbed__',
            'platform-activity' => '__absorbed__',
            'platform-documentation' => '__absorbed__',
            'platform-security' => '__absorbed__',
            'platform-plans' => '__absorbed__',
            // ADR-962 (H1) — legacy address kept as a NAMED redirect record (additional-routes.js) into the Documents space
            'company-workforce-documents' => '__absorbed__',
        ];

        if (array_key_exists($routeName, $overrides)) {
            return $overrides[$routeName];
        }

        // Generic resolution: replace scope prefix + dashes with path
        // Scope 'admin' maps to 'platform' directory and 'platform-' route prefix
        $dir = $scope === 'admin' ? 'platform' : $scope;
        $prefix = $dir . '-';

        if (!str_starts_with($routeName, $prefix)) {
            return null;
        }

        $rest = substr($routeName, strlen($prefix));
        $path = str_replace('-', '/', $rest);

        // Try as directory with index.vue
        $indexPath = $base . '/' . $dir . '/' . $path . '/index.vue';
        if (file_exists($indexPath)) {
            return $indexPath;
        }

        // Try as flat file
        $flatPath = $base . '/' . $dir . '/' . $path . '.vue';
        if (file_exists($flatPath)) {
            return $flatPath;
        }

        return $indexPath; // Return expected path even if not found
    }
}
