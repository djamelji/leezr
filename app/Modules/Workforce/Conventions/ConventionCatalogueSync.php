<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Modules\Workforce\Conventions\Sources\ConventionSource;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ADR-915 — synchronises the shared convention catalogue with an official source. Traceable (one run, one version row
 * per published text, one change row per difference) and conservative :
 *  - a convention unknown to the catalogue is created INACTIVE (offered to nobody until the Platform activates it) ;
 *  - an imported provision is a DRAFT : it applies to nobody until the legal reviewer validates it (C1) ;
 *  - a VALIDATED provision is never modified : a different value from the source is recorded as a change to review ;
 *  - activity criteria are kept only with their source reference ; nothing is guessed.
 */
final class ConventionCatalogueSync
{
    public function run(ConventionSource $source, string $marketKey): ConventionSyncRun
    {
        $lock = Cache::lock('conventions-sync:'.$marketKey, (int) config('conventions.sync.lock_seconds', 900));
        if (! $lock->get()) {
            return ConventionSyncRun::create(['source' => $source->name(), 'market_key' => $marketKey, 'status' => 'refused', 'error' => 'already_running',
                'started_at' => now(), 'finished_at' => now()]);
        }
        try {
            $run = ConventionSyncRun::create(['source' => $source->name(), 'market_key' => $marketKey, 'status' => 'running', 'started_at' => now()]);
            $available = $source->available();
            if (! $available['ok']) {
                $run->update(['status' => 'refused', 'error' => $available['reason'], 'finished_at' => now()]);

                return $run;
            }
            $stats = ['conventions' => 0, 'created' => 0, 'versions' => 0, 'provisions_added' => 0, 'provisions_changed' => 0, 'held_for_review' => 0, 'criteria_changed' => 0];
            $known = ConventionCollective::query()->forMarket($marketKey)->pluck('idcc')->all();
            try {
                foreach ($source->fetch($marketKey, $known) as $record) {
                    DB::transaction(function () use ($record, $marketKey, $source, $run, &$stats) { $this->record($record, $marketKey, $source->name(), $run, $stats); }); // by reference : counts survive
                    $stats['conventions']++;
                }
            } catch (\Throwable $e) {
                $run->update(['status' => 'failed', 'stats' => $stats, 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);

                return $run;
            }
            $run->update(['status' => 'succeeded', 'stats' => $stats, 'finished_at' => now()]);

            return $run;
        } finally {
            $lock->release();
        }
    }

    private function record(array $r, string $market, string $source, ConventionSyncRun $run, array &$stats): void
    {
        $criteria = ! empty($r['activity_criteria']['codes']) && ! empty($r['activity_criteria']['reference'])
            ? ['codes' => array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), $r['activity_criteria']['codes']))),
                'reference' => (string) $r['activity_criteria']['reference'], 'source' => $source, 'as_of' => now()->toDateString()]
            : null;

        $cc = ConventionCollective::query()->forMarket($market)->byIdcc((string) $r['idcc'])->lockForUpdate()->first();
        if (! $cc) {
            $cc = ConventionCollective::create(['idcc' => (string) $r['idcc'], 'market_key' => $market, 'short_name' => mb_substr((string) ($r['short_name'] ?? $r['title']), 0, 255),
                'full_name' => (string) $r['title'], 'is_active' => false, 'source_ref' => $r['source_ref'], 'legal_source_url' => $r['source_url'] ?? null,
                'activity_criteria' => $criteria, 'metadata' => ['imported_from' => $source]]);
            $this->change($cc, $run, 'new_convention', after: ['idcc' => $cc->idcc, 'title' => $cc->full_name]);
            $stats['created']++;
        } else {
            $cc->fill(array_filter(['source_ref' => $cc->source_ref ?: $r['source_ref'], 'legal_source_url' => $cc->legal_source_url ?: ($r['source_url'] ?? null)]));
            if ($criteria !== null && self::canon($criteria['codes']) !== self::canon($cc->activity_criteria['codes'] ?? null)) {
                $this->change($cc, $run, 'criteria_changed', before: $cc->activity_criteria, after: $criteria);
                $cc->activity_criteria = $criteria;
                $stats['criteria_changed']++;
            }
            $cc->save();
        }
        $this->officialScope($cc, $r['official_scope'] ?? null, $source, $run, $stats);

        foreach ($r['versions'] ?? [] as $v) {
            if (empty($v['source_ref'])) {
                continue;
            }
            $hash = hash('sha256', self::canon([$v['source_ref'], $v['label'] ?? null, $v['effective_from'] ?? null, $v['effective_until'] ?? null]));
            $version = ConventionVersion::firstOrCreate(
                ['convention_collective_id' => $cc->id, 'source' => $source, 'source_ref' => (string) $v['source_ref'], 'content_hash' => $hash],
                ['kind' => ($v['kind'] ?? 'base') === 'amendment' ? 'amendment' : 'base', 'label' => mb_substr((string) ($v['label'] ?? $v['source_ref']), 0, 255),
                    'source_url' => $v['source_url'] ?? null, 'effective_from' => $v['effective_from'] ?? null, 'effective_until' => $v['effective_until'] ?? null,
                    'published_on' => $v['published_on'] ?? null, 'sync_run_id' => $run->id]);
            if ($version->wasRecentlyCreated) {
                $this->change($cc, $run, $version->kind === 'amendment' ? 'amendment' : 'new_version', version: $version, from: $version->effective_from?->toDateString(),
                    after: ['label' => $version->label, 'source_ref' => $version->source_ref]);
                $stats['versions']++;
            }
        }

        foreach ($r['provisions'] ?? [] as $p) {
            $this->provision($cc, $p, $source, $run, $stats);
        }
    }

    /**
     * ADR-932 — the activity codes CITED by the official scope of the convention, kept apart from the observed
     * declarations (`codes` / `observed`) : `activity_criteria.official` ; replaced only when the text changes.
     */
    private function officialScope(ConventionCollective $cc, ?array $scope, string $source, ConventionSyncRun $run, array &$stats): void
    {
        if (empty($scope['reference']) || ! isset($scope['codes']) || ! is_array($scope['codes'])) {
            return;
        }
        $before = $cc->activity_criteria['official'] ?? null;
        if ($before !== null && self::canon($before['codes'] ?? null) === self::canon($scope['codes'])) {
            return;
        }
        $after = ['codes' => $scope['codes'], 'reference' => (string) $scope['reference'], 'source' => $source, 'as_of' => (string) ($scope['as_of'] ?? now()->toDateString())];
        $cc->activity_criteria = array_merge($cc->activity_criteria ?? [], ['official' => $after]);
        $cc->save();
        if ($before !== null) {
            $this->change($cc, $run, 'criteria_changed', before: ['official' => array_keys($before['codes'] ?? [])], after: ['official' => array_keys($after['codes'])]);
        }
        $stats['scope_changed'] = ($stats['scope_changed'] ?? 0) + 1;
    }

    private function provision(ConventionCollective $cc, array $p, string $source, ConventionSyncRun $run, array &$stats): void
    {
        $res = ProvisionSubmission::submit($cc, $p, 'import:'.$source, $run->id); // ADR-916 : one entry for sync and extraction
        match ($res['outcome']) {
            'submitted' => $res['change']?->kind === 'rule_added' ? $stats['provisions_added']++ : $stats['provisions_changed']++,
            'held_for_review' => $stats['held_for_review']++,
            default => null,
        };
    }

    private function change(ConventionCollective $cc, ConventionSyncRun $run, string $kind, ?ConventionVersion $version = null, ?ConventionCollectiveRule $rule = null,
        ?string $from = null, ?array $before = null, ?array $after = null): ConventionChange
    {
        return ConventionChange::create(['convention_collective_id' => $cc->id, 'convention_version_id' => $version?->id, 'convention_collective_rule_id' => $rule?->id,
            'sync_run_id' => $run->id, 'kind' => $kind, 'rule_key' => $rule?->rule_key, 'population_key' => $rule?->population_key,
            'effective_from' => $from, 'before' => $before, 'after' => $after, 'status' => 'open']);
    }

    private static function canon(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                sort($v);
            } else {
                ksort($v);
            }

            return json_encode(array_map(fn ($x) => is_array($x) ? json_decode(self::canon($x), true) : $x, $v));
        }

        return json_encode($v);
    }
}
