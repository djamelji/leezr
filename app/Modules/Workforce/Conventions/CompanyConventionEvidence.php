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

    protected $fillable = ['company_id', 'source', 'identifier', 'declared_idcc', 'head_office_idcc', 'activity_code', 'fetched_at'];

    protected $casts = ['declared_idcc' => 'array', 'head_office_idcc' => 'array', 'fetched_at' => 'datetime'];

    /** ADR-918 — one official lookup per SIREN and day (the signup preview and the creation share it) */
    public static function lookup(CompanyRegistry $registry, string $siret): ?array
    {
        $siren = substr(preg_replace('/\D/', '', $siret), 0, 9);
        if (! config('conventions.registry.enabled')) {
            return null; // no outbound call where it was not enabled
        }

        return strlen($siren) === 9 ? \Illuminate\Support\Facades\Cache::remember('company-registry:'.$siren, 86400, fn () => $registry->declared($siren)) : null;
    }

    /** @return array{status: string, declared?: list<string>} */
    public static function refreshFor(Company $company, CompanyRegistry $registry, ?\App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory $directory = null): array
    {
        $siret = preg_replace('/\D/', '', (string) (CompanyLegalIdentity::for($company)['siret'] ?? $company->siret));
        if (strlen((string) $siret) < 9) {
            return ['status' => 'no_identifier'];
        }
        $found = self::lookup($registry, $siret);
        if ($found === null) {
            return ['status' => 'not_found'];
        }
        self::updateOrCreate(['company_id' => $company->id, 'source' => $registry->name()],
            ['identifier' => $found['siren'], 'declared_idcc' => $found['declared'], 'head_office_idcc' => $found['head_office_declared'] ?? null,
                'activity_code' => $found['activity_code'], 'fetched_at' => now()]);

        foreach ($directory ? $found['declared'] : [] as $idcc) {
            ConventionCatalogue::ensure($idcc, (string) $company->market_key, $directory); // a declared convention gets its official identity
        }

        return ['status' => 'ok', 'declared' => $found['declared'], 'activity_code' => $found['activity_code']];
    }
}
