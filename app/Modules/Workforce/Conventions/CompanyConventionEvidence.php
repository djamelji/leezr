<?php

namespace App\Modules\Workforce\Conventions;

use App\Company\Fields\ReadModels\CompanyLegalIdentity;
use App\Core\Models\Company;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-916 — the conventions a company DECLARES at the official registry (its own DSN), refreshed from its SIRET.
 * Read by the discovery as the strongest evidence ; it never confirms the convention for the company.
 */
class CompanyConventionEvidence extends Model
{
    protected $table = 'company_convention_evidence';

    protected $fillable = ['company_id', 'source', 'identifier', 'declared_idcc', 'activity_code', 'fetched_at'];

    protected $casts = ['declared_idcc' => 'array', 'fetched_at' => 'datetime'];

    /** @return array{status: string, declared?: list<string>} */
    public static function refreshFor(Company $company, CompanyRegistry $registry, ?\App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory $directory = null): array
    {
        $siret = preg_replace('/\D/', '', (string) (CompanyLegalIdentity::for($company)['siret'] ?? $company->siret));
        if (strlen((string) $siret) < 9) {
            return ['status' => 'no_identifier'];
        }
        $found = $registry->declared($siret);
        if ($found === null) {
            return ['status' => 'not_found'];
        }
        self::updateOrCreate(['company_id' => $company->id, 'source' => $registry->name()],
            ['identifier' => $found['siren'], 'declared_idcc' => $found['declared'], 'activity_code' => $found['activity_code'], 'fetched_at' => now()]);

        foreach ($directory ? $found['declared'] : [] as $idcc) {
            ConventionCatalogue::ensure($idcc, (string) $company->market_key, $directory); // a declared convention gets its official identity
        }

        return ['status' => 'ok', 'declared' => $found['declared'], 'activity_code' => $found['activity_code']];
    }
}
