<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory;
use App\Modules\Workforce\Conventions\Sources\ConventionIdcc;

/** ADR-916 — finds a convention of the catalogue by IDCC, or catalogues it from its official identity (never invented). */
final class ConventionCatalogue
{
    public static function find(string $idcc, string $market): ?ConventionCollective
    {
        $num = ConventionIdcc::normalize($idcc);

        return ConventionCollective::query()->forMarket($market)->get()->first(fn ($c) => ConventionIdcc::normalize($c->idcc) === $num);
    }

    public static function ensure(string $idcc, string $market, CdtnAgreementDirectory $directory, ?int $runId = null): ?ConventionCollective
    {
        if ($cc = self::find($idcc, $market)) {
            return $cc;
        }
        $id = $directory->find($idcc);
        if (! $id) {
            return null;
        }
        $cc = ConventionCollective::create(['idcc' => $id['idcc'], 'market_key' => $market, 'short_name' => mb_substr($id['short_title'] ?: $id['title'], 0, 255), 'full_name' => $id['title'],
            'is_active' => true, 'source_ref' => $id['kali_ref'], 'legal_source_url' => $id['url'], 'metadata' => ['imported_from' => 'cdtn', 'headcount' => $id['headcount']]]);
        ConventionChange::create(['convention_collective_id' => $cc->id, 'sync_run_id' => $runId, 'kind' => 'new_convention', 'after' => ['idcc' => $cc->idcc, 'title' => $cc->full_name], 'status' => 'open']);

        return $cc;
    }
}
