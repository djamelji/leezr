<?php

namespace App\Modules\Platform\Companies\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleLifecycle;
use App\Core\Modules\ModuleLifecycleIntent;
use App\Modules\Platform\Companies\ReadModels\CompanyModuleExplanation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CompanyModuleController
{
    public function enable(Request $request, int $companyId, string $key): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        // P3-a — keeping a module whose deactivation is scheduled = cancelling that scheduling (as on the Company side)
        if (ModuleLifecycle::pending($company, $key)?->action === ModuleLifecycleIntent::DEACTIVATE) {
            $result = ModuleLifecycle::cancel($company, $key);
            if ($result['success']) {
                app(AuditLogger::class)->logPlatform(AuditAction::MODULE_LIFECYCLE_CANCELLED, 'company_module', "{$company->id}:{$key}",
                    ['metadata' => ['company_id' => $company->id, 'module_key' => $key]]);
            }

            return response()->json(self::explained($company, $result['data']), $result['status']);
        }
        $result = ModuleActivationEngine::enable($company, $key);

        if ($result['success']) {
            Log::info('platform.module.enabled', [
                'module_key' => $key,
                'company_id' => $company->id,
                'user_id' => $request->user()->id,
                'activated' => $result['data']['activated'] ?? [],
            ]);

            app(AuditLogger::class)->logPlatform(
                AuditAction::MODULE_ENABLED, 'company_module', "{$company->id}:{$key}",
                ['metadata' => ['company_id' => $company->id, 'module_key' => $key]],
            );
        }

        return response()->json(self::explained($company, $result['data']), $result['status']);
    }

    public function disable(Request $request, int $companyId, string $key): JsonResponse
    {
        $company = Company::findOrFail($companyId);
        // P3-a — the same lifecycle as the company : a paid add-on stays available until the end of its paid period
        $result = ModuleLifecycle::deactivate($company, $key, $request->boolean('cascade'), null, null, $request->user()?->id);
        if ($result['success'] && isset($result['data']['scheduled'])) {
            app(AuditLogger::class)->logPlatform(AuditAction::MODULE_LIFECYCLE_SCHEDULED, 'company_module', "{$company->id}:{$key}",
                ['metadata' => ['company_id' => $company->id, 'module_key' => $key, ...$result['data']['scheduled']]]);

            return response()->json(self::explained($company, $result['data']), $result['status']);
        }

        if ($result['success']) {
            Log::info('platform.module.disabled', [
                'module_key' => $key,
                'company_id' => $company->id,
                'user_id' => $request->user()->id,
                'deactivated' => $result['data']['deactivated'] ?? [],
            ]);

            app(AuditLogger::class)->logPlatform(
                AuditAction::MODULE_DISABLED, 'company_module', "{$company->id}:{$key}",
                ['metadata' => ['company_id' => $company->id, 'module_key' => $key]],
            );
        }

        return response()->json(self::explained($company, $result['data']), $result['status']);
    }

    /** ADR-962.40 — Platform receives the explained module list (why, decision, alerts), never the bare company payload */
    private static function explained(Company $company, array $data): array
    {
        if (isset($data['modules'])) {
            $data['modules'] = CompanyModuleExplanation::forCompany($company);
        }

        return $data;
    }
}
