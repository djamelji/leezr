<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Workforce\ConventionCollective;
use Illuminate\Support\Collection;

/**
 * ADR-938 — THE candidate conventions of a trade's activities, read by Platform (JobDomain › Règles de travail) AND by
 * the Company (signup, HR settings, establishments, contracts). Computed at read time from the stores already fed by
 * ADR-915/916/921/932/933 — nothing duplicated, so any change of the official catalogue is taken into account at once.
 *
 * Evidence, by decreasing probative value (none of them is a proof of applicability : the company confirms) :
 *   official_scope          the convention's official scope (KALI, article cited) names the activity code ;
 *   published_criteria      the convention's published activity criteria contain the code (snapshot / registry) ;
 *   administered            Platform associated it to the activity (or the whole trade), with a justification ;
 *   official_scope_partial  the official scope names the code PARTIALLY or under a CONDITION → « to examine » ;
 *   observed                companies of the activity declare it (DSN / official directory) — a statistical index.
 * Platform exclusions (justified) remove a convention ; an official scope EXCLUDING the code removes it too. A convention
 * whose legal effect has ended is never proposed. `is_active` (generic list of the market) is NOT a filter : a convention
 * without validated rules is still a real convention — its legal status is shown, not hidden.
 */
final class ConventionCandidates
{
    public const RANK = ['official_scope' => 1, 'published_criteria' => 1, 'administered' => 2, 'official_scope_partial' => 3, 'observed' => 4];

    /** @var Collection<int, ConventionCollective>|null */
    private ?Collection $catalogue = null;

    private ?string $catalogueMarket = null;

    /**
     * Candidates for activity codes of a trade. `$codes` = the company's own code ; null = every activity of the trade.
     *
     * @return array{codes: list<string>, candidates: list<array>, excluded: list<array>, ambiguous: bool}
     */
    public function forActivity(Jobdomain $jd, string $market, ?array $codes = null): array
    {
        $tradeCodes = ConventionDiscovery::codes((array) (($jd->activity_codes ?? [])[$market] ?? []));
        $codes = $codes === null ? $tradeCodes : ConventionDiscovery::codes($codes);
        $assoc = JobdomainConventionAssociation::query()->where('jobdomain_key', $jd->key)->where('market_key', $market)->get()
            ->filter(fn ($a) => $a->activity_code === '' || in_array(ConventionDiscovery::codes([$a->activity_code])[0] ?? '', $codes, true));
        $refs = collect((array) ($jd->convention_refs ?? []))->where('market_key', $market)->pluck('convention_collective_id')->filter()->map(fn ($v) => (int) $v)->all();
        $today = now()->toDateString();
        $show = fn (string $c) => strlen($c) === 5 ? substr($c, 0, 2).'.'.substr($c, 2) : $c; // « 4941B » → « 49.41B »
        $found = [];
        $excluded = [];
        foreach ($this->catalogue($market) as $cc) {
            $evidence = [];
            /** @var string $code normalised (« 4941B ») ; shown with its dot */
            $officialExclusion = null;
            foreach ($codes as $code) {
                $m = $this->official($cc, $code);
                if ($m !== null && ($m['mention'] ?? null) === 'cited') {
                    $partial = (bool) ($m['partial'] ?? false) || (bool) ($m['conditional'] ?? false);
                    $evidence[] = ['type' => $partial ? 'official_scope_partial' : 'official_scope', 'code' => $show($code), 'article' => $m['article'] ?? null,
                        'excerpt' => $m['excerpt'] ?? null, 'partial' => (bool) ($m['partial'] ?? false), 'conditional' => (bool) ($m['conditional'] ?? false), 'via' => $m['via'] ?? null];
                } elseif ($m !== null && ($m['mention'] ?? null) === 'excluded') {
                    $officialExclusion = ['code' => $show($code), 'article' => $m['article'] ?? null, 'excerpt' => $m['excerpt'] ?? null];
                }
                // published criteria — unless they only restate observations (ADR-916 writes observed codes there)
                if (($cc->activity_criteria['basis'] ?? null) !== 'observed_declarations' && $this->observed($cc, $code) === null
                    && in_array($code, ConventionDiscovery::codes((array) ($cc->activity_criteria['codes'] ?? [])), true)) {
                    $evidence[] = ['type' => 'published_criteria', 'code' => $show($code), 'reference' => $cc->activity_criteria['reference'] ?? null];
                }
                $obs = $this->observed($cc, $code);
                if ($obs !== null) {
                    $evidence[] = ['type' => 'observed', 'code' => $show($code), 'share' => (float) ($obs['share'] ?? 0), 'sample' => $obs['sample'] ?? null, 'as_of' => $obs['as_of'] ?? null];
                }
            }
            $decisions = $assoc->where('convention_collective_id', $cc->id);
            // the trade's references set in Platform › Général (ADR-799) : trade-wide inclusions, read live
            if (in_array($cc->id, $refs, true) && $decisions->where('activity_code', '')->isEmpty()) {
                $evidence[] = ['type' => 'administered', 'code' => null, 'justification' => null, 'conditions' => null, 'association_id' => null, 'reference' => true];
            }
            $exclusion = $decisions->firstWhere('decision', 'exclude');
            foreach ($decisions->where('decision', 'include') as $d) {
                $evidence[] = ['type' => 'administered', 'code' => $d->activity_code ?: null, 'justification' => $d->justification, 'conditions' => $d->conditions, 'association_id' => $d->id];
            }
            if ($evidence === [] && ! $exclusion) {
                continue;
            }
            $row = $this->present($cc) + ['evidence' => $evidence, 'best' => collect($evidence)->min(fn ($e) => self::RANK[$e['type']]) ?? 9,
                'associations' => $decisions->map(fn ($d) => ['id' => $d->id, 'decision' => $d->decision, 'code' => $d->activity_code ?: null, 'justification' => $d->justification,
                    'conditions' => $d->conditions, 'stale' => $this->stale($d, $cc), 'decided_at' => $d->updated_at?->toIso8601String()])->values()->all()];
            if ($cc->effective_until !== null && $cc->effective_until->toDateString() < $today) {
                $excluded[] = $row + ['reason' => 'ended'];
            } elseif ($exclusion) {
                $excluded[] = $row + ['reason' => 'administered', 'justification' => $exclusion->justification];
            } elseif ($officialExclusion && ! collect($evidence)->contains(fn ($e) => $e['type'] === 'administered')) {
                $excluded[] = $row + ['reason' => 'official_exclusion', 'official_exclusion' => $officialExclusion];
            } elseif ($evidence !== []) {
                $found[] = $row;
            }
        }
        // ADR-933 kept : between conventions citing the same code, the one whose official scope covers MORE of the trade's
        // NAF divisions ranks first (road transport cites many 49.xx / 52.xx codes ; a dairy convention cites one road collection)
        $divisions = collect(array_merge($tradeCodes, $codes))->map(fn ($c) => substr($c, 0, 2))->unique()->all();
        $fit = fn (array $c) => collect((array) ($this->catalogue($market)->firstWhere('id', $c['id'])?->activity_criteria['official']['codes'] ?? []))
            ->keys()->filter(fn ($k) => in_array(substr(ConventionDiscovery::codes([$k])[0] ?? '', 0, 2), $divisions, true))->count();
        $found = array_map(fn ($c) => $c + ['trade_fit' => $fit($c)], $found);
        $candidates = collect($found)->sortBy([
            fn ($a, $b) => $a['best'] <=> $b['best'],
            fn ($a, $b) => $b['trade_fit'] <=> $a['trade_fit'],
            fn ($a, $b) => $this->maxShare($b) <=> $this->maxShare($a),
            fn ($a, $b) => count($b['evidence']) <=> count($a['evidence']),
            fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']),
        ])->values();
        $strong = $candidates->filter(fn ($c) => $c['best'] <= 1);
        $observedTop = $candidates->map(fn ($c) => $this->maxShare($c))->max() ?? 0;

        return ['codes' => array_map($show, $codes), 'candidates' => $candidates->all(), 'excluded' => array_values($excluded),
            // several conventions with official evidence, a partial / conditional mention, or a weak observed majority
            'ambiguous' => $strong->count() > 1 || $candidates->contains(fn ($c) => $c['best'] === 3) || ($strong->isEmpty() && $observedTop > 0 && $observedTop < 0.8),
            'stale' => $candidates->merge($excluded)->contains(fn ($c) => collect($c['associations'])->contains('stale', true))];
    }

    /** The official mention of a code in a convention's scope, as seen now (for the snapshot kept with a decision). */
    public function official(ConventionCollective $cc, string $code): ?array
    {
        foreach ((array) ($cc->activity_criteria['official']['codes'] ?? []) as $k => $m) {
            if ((ConventionDiscovery::codes([$k])[0] ?? null) === $code) {
                return (array) $m;
            }
        }

        return null;
    }

    private function observed(ConventionCollective $cc, string $code): ?array
    {
        foreach ((array) ($cc->activity_criteria['observed'] ?? []) as $k => $o) {
            if ((ConventionDiscovery::codes([$k])[0] ?? null) === $code) {
                return (array) $o;
            }
        }

        return null;
    }

    /** A decision is « to review » when the official evidence it was taken on has changed since. */
    private function stale(JobdomainConventionAssociation $d, ConventionCollective $cc): bool
    {
        if ($d->activity_code === '' || $d->evidence_snapshot === null) {
            return false;
        }
        $now = $this->official($cc, ConventionDiscovery::codes([$d->activity_code])[0] ?? '');

        return self::fingerprint($now) !== ($d->evidence_snapshot['fingerprint'] ?? null);
    }

    public static function fingerprint(?array $official): string
    {
        return $official === null ? 'none' : sha1(json_encode([$official['mention'] ?? null, (bool) ($official['partial'] ?? false), (bool) ($official['conditional'] ?? false), $official['article'] ?? null]));
    }

    private function maxShare(array $c): float
    {
        return (float) collect($c['evidence'])->where('type', 'observed')->max('share');
    }

    /** @return Collection<int, ConventionCollective> real conventions of the market (never a « no convention » marker) */
    private function catalogue(string $market): Collection
    {
        if ($this->catalogue === null || $this->catalogueMarket !== $market) {
            $this->catalogue = ConventionCollective::query()->forMarket($market)->with('rules')->get()
                ->filter(fn ($cc) => Sources\ConventionIdcc::isConvention((string) $cc->idcc))->values();
            $this->catalogueMarket = $market;
        }

        return $this->catalogue;
    }

    public function present(ConventionCollective $cc): array
    {
        $rules = $cc->relationLoaded('rules') ? $cc->rules : $cc->rules()->get();
        $validated = $rules->filter(fn ($r) => $r->isApplicable())->count();

        return ['id' => $cc->id, 'idcc' => $cc->idcc, 'name' => $cc->short_name ?: $cc->full_name, 'full_name' => $cc->full_name,
            // catalogue state ≠ legal review state ≠ association
            'in_force' => $cc->effective_until === null || $cc->effective_until->toDateString() >= now()->toDateString(),
            'official_source' => $cc->source_ref !== null || isset($cc->activity_criteria['official']), 'source_url' => $cc->legal_source_url,
            'rules_validated' => $validated, 'rules_to_review' => $rules->count() - $validated,
            'legal_status' => $rules->isEmpty() ? 'no_rules' : ($validated === $rules->count() ? 'validated' : ($validated > 0 ? 'partially_validated' : 'not_validated'))];
    }
}
