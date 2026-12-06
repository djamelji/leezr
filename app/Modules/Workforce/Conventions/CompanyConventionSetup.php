<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Settings\WorkingTimeSetupService;
use Illuminate\Validation\ValidationException;

/**
 * ADR-918 — THE convention step of a company's life, shared by the public signup and the Platform creation (parity) :
 *  - a convention is recorded only when the company CONFIRMED it (audited confirmation of ADR-799) — never inferred ;
 *  - its sub-sector, when it has one, is recorded with it (ADR-918 O3) ;
 *  - then the presets of the confirmed convention are applied to the NEW company (ConventionPresetApplier « create »).
 * For an existing company, the same confirmation only PROPOSES what is missing (« suggest », O8).
 */
final class CompanyConventionSetup
{
    public static function atCreation(Company $company, ?int $conventionId, bool $confirmed, ?string $scope, ?int $actorId): array
    {
        if ($conventionId === null || ! $confirmed) {
            return ['convention' => null, 'applied' => null]; // nothing recorded : the Home asks for it
        }
        self::confirm($company, $conventionId, $scope, $actorId);

        return ['convention' => $conventionId, 'applied' => app(ConventionPresetApplier::class)->apply($company->fresh(), 'create', $actorId)];
    }

    /** an existing company confirms (or changes) its convention / sub-sector : proposals only */
    public static function forExisting(Company $company, ?int $conventionId, ?string $scope, ?int $actorId): array
    {
        self::confirm($company, $conventionId, $scope, $actorId);

        return app(ConventionPresetApplier::class)->apply($company->fresh(), 'suggest', $actorId);
    }

    private static function confirm(Company $company, ?int $conventionId, ?string $scope, ?int $actorId): void
    {
        // ADR-938 : any real convention of the market in force (imported official conventions are not « active »)
        $cc = $conventionId !== null ? ConventionCollective::query()->forMarket((string) $company->market_key)
            ->where(fn ($w) => $w->whereNull('effective_until')->orWhereDate('effective_until', '>=', now()))->find($conventionId) : null;
        if ($conventionId !== null && ($cc === null || ! Sources\ConventionIdcc::isConvention((string) $cc->idcc))) {
            throw ValidationException::withMessages(['convention_collective_id' => __('validation.exists', ['attribute' => 'convention'])]);
        }
        if ((int) $company->default_convention_collective_id !== (int) $conventionId || $company->convention_confirmed_at === null) { // « to justify » stays unconfirmed (ADR-938)
            (new WorkingTimeSetupService($company))->confirmConvention($conventionId, $actorId, null, strict: false); // ADR-938
        }
        $company->refresh()->forceFill(['convention_scope' => $conventionId !== null && $scope ? mb_substr($scope, 0, 60) : null])->save();
    }
}
