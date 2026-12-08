<?php

namespace App\Modules\Workforce\Conventions\Sources;

use Illuminate\Support\Facades\Http;

/**
 * ADR-916 — the official company directory (API Recherche d'entreprises, DINUM) : the conventions each company DECLARES
 * in its social declarations (DSN, published by the Ministère du Travail) and its activity code. Two uses :
 *  - one company : what it declares (the strongest evidence of its applicable convention) ;
 *  - one activity code : which conventions the companies of that activity actually declare (observed shares).
 * Public, read-only, rate-limited by the provider (a pause between calls).
 */
final class CompanyRegistry
{
    public function __construct(private readonly string $baseUrl = 'https://recherche-entreprises.api.gouv.fr', private readonly int $pauseMs = 200) {}

    public function name(): string
    {
        return 'registry_dsn';
    }

    /**
     * The company's public identity and the conventions it declares : company-wide (all its establishments) and for its
     * head office alone. Only public identity fields are returned (never the officers' names).
     *
     * @return array{siren: string, declared: list<string>, head_office_declared: list<string>, activity_code: ?string, identity: array<string, mixed>}|null
     */
    public function declared(string $sirenOrSiret): ?array
    {
        $siren = substr(preg_replace('/\D/', '', $sirenOrSiret), 0, 9);
        if (strlen($siren) !== 9) {
            return null;
        }
        $res = Http::acceptJson()->timeout(20)->get(rtrim($this->baseUrl, '/').'/search', ['q' => $siren, 'per_page' => 1]);
        $r = collect((array) $res->json('results', []))->firstWhere('siren', $siren);
        if (! $res->successful() || ! $r) {
            return null;
        }
        $siege = (array) ($r['siege'] ?? []);
        // ADR-951 — the public API echoes an empty « ghost » record for an unknown SIREN (no name, no head office) :
        // that is « not found », never a found company with blank identity
        if (($r['nom_raison_sociale'] ?? null) === null && ($r['nom_complet'] ?? null) === null && $siege === []) {
            return null;
        }
        $headOffice = self::conventions((array) ($siege['liste_idcc'] ?? []));

        return ['siren' => $siren, 'declared' => self::conventions(array_merge((array) ($r['complements']['liste_idcc'] ?? []), $headOffice)),
            'head_office_declared' => $headOffice, 'activity_code' => $r['activite_principale'] ?? null,
            'identity' => ['name' => $r['nom_raison_sociale'] ?? $r['nom_complet'] ?? null, 'siret' => $siege['siret'] ?? null, 'legal_form_code' => $r['nature_juridique'] ?? null,
                'address' => trim(implode(' ', array_filter([$siege['numero_voie'] ?? null, $siege['type_voie'] ?? null, $siege['libelle_voie'] ?? null]))) ?: null,
                'postal_code' => $siege['code_postal'] ?? null, 'city' => $siege['libelle_commune'] ?? null,
                'open_establishments' => isset($r['nombre_etablissements_ouverts']) ? (int) $r['nombre_etablissements_ouverts'] : null, 'active' => ($r['etat_administratif'] ?? 'A') === 'A']];
    }

    /** @return array{sample: int, counts: array<string, int>, without: int} conventions declared by companies of one activity */
    public function observedForActivity(string $activityCode, int $pages = 4, int $perPage = 25): array
    {
        $counts = [];
        $sample = 0;
        $without = 0;
        for ($page = 1; $page <= $pages; $page++) {
            if ($page > 1 && $this->pauseMs > 0) {
                usleep($this->pauseMs * 1000);
            }
            $res = Http::acceptJson()->timeout(20)->get(rtrim($this->baseUrl, '/').'/search', [
                'activite_principale' => $activityCode, 'convention_collective_renseignee' => 'true', 'per_page' => $perPage, 'page' => $page]);
            if (! $res->successful()) {
                break;
            }
            $results = (array) $res->json('results', []);
            foreach ($results as $r) {
                $sample++;
                $declared = self::conventions((array) ($r['complements']['liste_idcc'] ?? []));
                $declared === [] ? $without++ : null;
                foreach ($declared as $i) {
                    $counts[$i] = ($counts[$i] ?? 0) + 1;
                }
            }
            if (count($results) < $perPage) {
                break;
            }
        }
        arsort($counts);

        return ['sample' => $sample, 'counts' => $counts, 'without' => $without];
    }

    /**
     * ADR-921 — activity codes of a TRADE, observed in the official registry : companies found for the trade's words,
     * their main activity counted. An INDEX only (never a proof of the applicable convention) — the share and the
     * sample are returned with each code.
     *
     * @return array{sample: int, codes: array<string, array{count: int, share: float}>}
     */
    public function activityCodesFor(string $words, int $pages = 2, int $perPage = 25, float $minShare = 0.1): array
    {
        $counts = [];
        $sample = 0;
        for ($page = 1; $page <= $pages; $page++) {
            if ($page > 1 && $this->pauseMs > 0) {
                usleep($this->pauseMs * 1000);
            }
            $res = Http::acceptJson()->timeout(20)->get(rtrim($this->baseUrl, '/').'/search', ['q' => $words, 'etat_administratif' => 'A', 'per_page' => $perPage, 'page' => $page]);
            if (! $res->successful()) {
                break;
            }
            $results = (array) $res->json('results', []);
            foreach ($results as $r) {
                $code = strtoupper(trim((string) ($r['activite_principale'] ?? '')));
                if (preg_match('/^\d{2}\.?\d{2}[A-Z]$/', $code)) {
                    $sample++;
                    $counts[$code] = ($counts[$code] ?? 0) + 1;
                }
            }
            if (count($results) < $perPage) {
                break;
            }
        }
        arsort($counts);
        $codes = [];
        foreach ($counts as $code => $n) {
            if ($sample > 0 && $n / $sample >= $minShare) {
                $codes[$code] = ['count' => $n, 'share' => round($n / $sample, 3)];
            }
        }

        return ['sample' => $sample, 'codes' => $codes];
    }

    /** @return list<string> */
    private static function conventions(array $idcc): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($i) => ConventionIdcc::isConvention((string) $i) ? ConventionIdcc::normalize((string) $i) : null, $idcc))));
    }
}
