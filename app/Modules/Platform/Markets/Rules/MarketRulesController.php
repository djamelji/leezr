<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ADR-880 — Platform › Market › Règles (doc 24 §2): the dated rules of a Market (payroll, working time, time tracking)
 * with their versions. Existing rows are NEVER edited here (the code owns legal references and SystemSync re-aligns
 * them, ADR-832): Platform publishes a NEW version of an existing rule, effective from tomorrow at the earliest, with a
 * mandatory source reference, after an impact simulation (companies of the Market, version in force). Audited.
 *
 * ADR-897 (Lot 6) — a new version is first PROPOSED (manage_markets), then VALIDATED and published by an operator
 * holding publish_market_rules — never the author himself when the four-eyes rule is on (config governance.four_eyes)
 * — or rejected with a reason. Reading needs view_markets (or one of the two other rights). History shows who
 * proposed and who validated each Platform version.
 */
class MarketRulesController
{
    public function index(string $marketKey): JsonResponse
    {
        Market::query()->where('key', $marketKey)->firstOrFail();
        // C1 — every scope (national and subdivisions) is listed here
        $rows = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->orderBy('domain')->orderBy('rule_key')->orderBy('scope')->orderByDesc('effective_from')->get();
        $today = now()->toDateString();
        $ready = self::proposalsReady();
        $origin = $ready ? MarketRuleProposal::query()->whereIn('market_rule_set_id', $rows->pluck('id'))->get()->keyBy('market_rule_set_id') : collect();
        // ADR-934 — the trail of the legal decisions of each version (who, when, decision, note, source attested)
        $trail = \App\Core\Audit\PlatformAuditLog::query()->where('action', 'market_rule.legal_review')->where('target_type', 'market_rule_set')
            ->whereIn('target_id', $rows->pluck('id')->map(fn ($id) => (string) $id))->orderBy('id')->get(['target_id', 'actor_id', 'diff_after', 'metadata', 'created_at'])->groupBy('target_id');
        $imported = RuleLegalReviewService::importers($rows->pluck('id')->all()); // ADR-946 : the importer is the author of an imported version
        $anomalies = RuleReviewAnomalies::forMarket($marketKey); // ADR-958 — read-only signals for the reviewer
        $names = self::names($origin->pluck('proposed_by')->merge($origin->pluck('decided_by'))->merge($rows->pluck('legal_reviewed_by'))->merge($trail->flatten()->pluck('actor_id'))->merge(array_values($imported))->filter()->unique()->all());

        return response()->json(['rules' => $rows->groupBy(fn ($r) => $r->domain.'|'.$r->rule_key.'|'.$r->scope)->map(function ($versions) use ($today, $origin, $names, $trail, $imported, $anomalies) {
            $inForce = $versions->first(fn ($v) => $v->effective_from->toDateString() <= $today && (! $v->effective_until || $v->effective_until->toDateString() >= $today));

            $consumers = RuleConsumerRegistry::consumersOf($versions->first()->domain, $versions->first()->rule_key); // ADR-958.1 — what a validation unlocks

            return ['domain' => $versions->first()->domain, 'rule_key' => $versions->first()->rule_key, 'scope' => $versions->first()->scope, 'in_force_id' => $inForce?->id,
                'consumers' => $consumers, 'priority' => RuleConsumerRegistry::tier($consumers),
                'versions' => $versions->map(fn ($v) => ['id' => $v->id, 'value' => $v->value, 'effective_from' => $v->effective_from->toDateString(),
                    'effective_until' => $v->effective_until?->toDateString(), 'source' => $v->source, 'reference' => $v->reference,
                    'proposed_by' => ($o = $origin->get($v->id))?->proposed_by ?? ($imported[$v->id] ?? null), 'validated_by' => $o?->decided_by,
                    'proposed_by_name' => $o ? ($names[$o->proposed_by] ?? null) : (isset($imported[$v->id]) ? ($names[$imported[$v->id]] ?? null) : null),
                    'validated_by_name' => $o ? ($names[$o->decided_by] ?? null) : null, 'imported' => ! $o && isset($imported[$v->id]),
                    // C1 — articulation (null = historical behaviour coded in the engine), review status and legal trace
                    'articulation' => $v->articulation, 'review_status' => $v->effectiveReviewStatus(),
                    'legal_reviewed_by_name' => $v->legal_reviewed_by ? ($names[$v->legal_reviewed_by] ?? null) : null,
                    'legal_reviewed_at' => $v->legal_reviewed_at?->toIso8601String(), 'legal_review_note' => $v->legal_review_note,
                    'review_origin' => $v->review_origin, 'review_evidence' => $v->review_evidence, // ADR-960
                    'history' => ($trail[(string) $v->id] ?? collect())->map(fn ($l) => ['by' => $names[$l->actor_id] ?? null, 'at' => $l->created_at?->toIso8601String(),
                        'decision' => $l->metadata['decision'] ?? null, 'note' => $l->diff_after['note'] ?? null, 'source_checked' => (bool) ($l->metadata['source_checked'] ?? false)])->values(),
                    'anomalies' => $anomalies[$v->id] ?? [],
                    'state' => $v->id === $inForce?->id ? 'in_force' : ($v->effective_from->toDateString() > $today ? 'scheduled' : 'past')])->values()];
        })->values(), 'companies' => Company::query()->where('market_key', $marketKey)->count(),
            'definitions' => \App\Core\Rules\RuleDefinitionRegistry::all(),
            // C2.2.1 — the essential working-time referential of this Market : missing ⇒ Companies cannot publish plannings
            'essential' => collect(\App\Core\Rules\RuleDefinitionRegistry::essential())->map(function ($d) use ($rows, $today) {
                $v = $rows->first(fn ($r) => $r->domain === $d['domain'] && $r->rule_key === $d['rule_key'] && ($r->scope ?? 'national') === 'national'
                    && $r->effective_from->toDateString() <= $today && (! $r->effective_until || $r->effective_until->toDateString() >= $today));

                return $d + ['status' => $v ? $v->effectiveReviewStatus() : 'missing'];
            })->values(),
            'modes' => \App\Core\Rules\ArticulationMode::ALL,
            'subdivisions' => app(MarketGeographyService::class)->subdivisions($marketKey),
            'legal_reviewers' => RuleLegalReviewService::designatedCount(),
            'can_legal_review' => RuleLegalReviewService::canReview(request()->user('platform')),
            'four_eyes' => (bool) config('governance.four_eyes', true),
            'proposals_available' => $ready,
            'proposals' => ! $ready ? [] : MarketRuleProposal::query()->where('market_key', $marketKey)->orderByRaw("status = 'pending' desc")->orderByDesc('id')->limit(50)->get()
                ->map(fn ($p) => $this->proposalRow($p))->values()]);
    }

    /** Operator display names (first + last name) — operators only, never Company data. */
    private static function names(array $ids): \Illuminate\Support\Collection
    {
        return \App\Platform\Models\PlatformUser::query()->whereIn('id', $ids)->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
    }

    private function proposalRow(MarketRuleProposal $p): array
    {
        $names = self::names(array_filter([$p->proposed_by, $p->decided_by]));

        return ['id' => $p->id, 'domain' => $p->domain, 'rule_key' => $p->rule_key, 'scope' => $p->scope ?? MarketRuleSet::NATIONAL, 'articulation' => $p->articulation,
            'value' => $p->value, 'effective_from' => $p->effective_from->toDateString(),
            'reference' => $p->reference, 'status' => $p->status, 'proposed_by' => $p->proposed_by, 'proposed_by_name' => $names[$p->proposed_by] ?? null,
            'decided_by_name' => $p->decided_by ? ($names[$p->decided_by] ?? null) : null, 'decided_at' => $p->decided_at?->toIso8601String(),
            'decision_reason' => $p->decision_reason, 'market_rule_set_id' => $p->market_rule_set_id, 'created_at' => $p->created_at?->toIso8601String()];
    }

    /** Impact of a new version (no write): companies concerned and the version it replaces. */
    public function simulate(Request $request, string $marketKey): JsonResponse
    {
        [$current, $data] = $this->validated($request, $marketKey);

        return response()->json(['companies' => Company::query()->where('market_key', $marketKey)->count(), 'replaces' => $current?->value, 'new' => $data['value'], 'effective_from' => $data['effective_from']]);
    }

    /** Prepare a new dated version : it does not exist for anyone until validated. */
    /** ADR-897 — an environment not yet migrated reads the rules (no proposal) instead of failing. */
    private static function proposalsReady(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('market_rule_proposals');
    }

    public function propose(Request $request, string $marketKey): JsonResponse
    {
        abort_unless(self::proposalsReady(), 503, __('market_rules.not_migrated'));
        [$current, $data] = $this->validated($request, $marketKey);
        if (MarketRuleProposal::query()->where('market_key', $marketKey)->where('domain', $data['domain'])->where('rule_key', $data['rule_key'])->where('scope', $data['scope'])->where('status', MarketRuleProposal::PENDING)->exists()) {
            throw ValidationException::withMessages(['rule_key' => __('market_rules.pending_exists')]);
        }
        $p = MarketRuleProposal::query()->create(['market_key' => $marketKey, 'domain' => $data['domain'], 'rule_key' => $data['rule_key'], 'value' => $data['value'],
            'scope' => $data['scope'], 'articulation' => $data['articulation'],
            'effective_from' => $data['effective_from'], 'reference' => $data['reference'], 'status' => MarketRuleProposal::PENDING, 'proposed_by' => (int) $request->user()->id]);
        app(AuditLogger::class)->logPlatform('market_rule.version_proposed', 'market_rule_proposal', (string) $p->id, ['diffBefore' => ['value' => $current?->value], 'diffAfter' => ['value' => $p->value, 'effective_from' => $data['effective_from'], 'reference' => $data['reference']]]);

        return response()->json(['proposal' => $this->proposalRow($p)], 201);
    }

    /** Validate and publish (publish_market_rules ; never the author when the four-eyes rule is on). */
    public function approve(Request $request, string $marketKey, int $proposalId): JsonResponse
    {
        return app(MarketRuleProposalService::class)->transaction(function () use ($request, $marketKey, $proposalId) {
            $p = $this->pending($marketKey, $proposalId);
            $this->assertNotAuthor($request, $p);
            $request->merge(['domain' => $p->domain, 'rule_key' => $p->rule_key, 'value' => $p->value, 'effective_from' => $p->effective_from->toDateString(), 'reference' => $p->reference,
                'scope' => $p->scope ?? MarketRuleSet::NATIONAL, 'articulation' => $p->articulation]);
            [$current] = $this->validated($request, $marketKey); // re-checked at validation time (date still in the future, structure, free date)
            $row = app(MarketRuleProposalService::class)->publish($p, (int) $request->user()->id, $current?->value);

            return response()->json(['id' => $row->id, 'proposal' => $this->proposalRow($p->fresh())]);
        });
    }

    public function reject(Request $request, string $marketKey, int $proposalId): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|min:3|max:500'])['reason'];
        $p = $this->pending($marketKey, $proposalId);
        $this->assertNotAuthor($request, $p);
        $p->update(['status' => MarketRuleProposal::REJECTED, 'decided_by' => (int) $request->user()->id, 'decided_at' => now(), 'decision_reason' => $reason]);
        app(AuditLogger::class)->logPlatform('market_rule.version_rejected', 'market_rule_proposal', (string) $p->id, ['metadata' => ['reason' => $reason]]);

        return response()->json(['proposal' => $this->proposalRow($p->fresh())]);
    }

    /** The author withdraws his own pending proposal. */
    public function withdraw(Request $request, string $marketKey, int $proposalId): JsonResponse
    {
        $p = $this->pending($marketKey, $proposalId);
        abort_unless((int) $p->proposed_by === (int) $request->user()->id, 403, __('market_rules.only_author_withdraws'));
        $p->update(['status' => MarketRuleProposal::WITHDRAWN, 'decided_by' => (int) $request->user()->id, 'decided_at' => now()]);
        app(AuditLogger::class)->logPlatform('market_rule.version_withdrawn', 'market_rule_proposal', (string) $p->id);

        return response()->json(['proposal' => $this->proposalRow($p->fresh())]);
    }

    private function pending(string $marketKey, int $proposalId): MarketRuleProposal
    {
        $p = MarketRuleProposal::query()->where('market_key', $marketKey)->whereKey($proposalId)->lockForUpdate()->firstOrFail();
        if ($p->status !== MarketRuleProposal::PENDING) {
            abort(409, __('market_rules.already_decided'));
        }

        return $p;
    }

    private function assertNotAuthor(Request $request, MarketRuleProposal $p): void
    {
        if (config('governance.four_eyes', true) && (int) $p->proposed_by === (int) $request->user()->id) {
            abort(403, __('market_rules.four_eyes'));
        }
    }

    /**
     * C1 — a version may be scoped to a subdivision of the Market and carry its articulation (per value key). A FIRST
     * version (a Market or a subdivision without one) is accepted only for a rule DEFINED by the engine, with exactly
     * its structure : the value itself is data, proposed and reviewed like any version (never pre-filled).
     */
    private function validated(Request $request, string $marketKey): array
    {
        Market::query()->where('key', $marketKey)->firstOrFail();
        $data = $request->validate(['domain' => 'required|string|max:40', 'rule_key' => 'required|string|max:80', 'value' => 'required|array',
            'effective_from' => 'required|date|after:today', 'reference' => 'required|string|max:255',
            'scope' => 'nullable|string|max:40', 'articulation' => 'nullable|array']);
        $data['scope'] = $data['scope'] ?? MarketRuleSet::NATIONAL;
        if ($data['scope'] !== MarketRuleSet::NATIONAL && ! app(MarketGeographyService::class)->exists($marketKey, $data['scope'])) {
            throw ValidationException::withMessages(['scope' => __('market_rules.unknown_subdivision')]);
        }
        $versions = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->where('domain', $data['domain'])->where('rule_key', $data['rule_key']);
        $current = (clone $versions)->where('scope', $data['scope'])->activeAt(now())->orderByDesc('effective_from')->first();
        try {
            if (! $current) {
                \App\Core\Rules\RuleDefinitionRegistry::assertValue($data['domain'], $data['rule_key'], $data['value']);
            } elseif (array_keys($data['value']) !== array_keys((array) $current->value)) {
                throw ValidationException::withMessages(['value' => 'The new version must keep the structure of the rule ('.implode(', ', array_keys((array) $current->value)).').']);
            }
            \App\Core\Rules\RuleDefinitionRegistry::assertItems($data['domain'], $data['rule_key'], $data['value']); // ADR-962.75
            $data['articulation'] = \App\Core\Rules\ArticulationMode::normalise($data['articulation'] ?? null, array_keys($data['value']));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['value' => $e->getMessage()]);
        }
        if ((clone $versions)->where('scope', $data['scope'])->whereDate('effective_from', $data['effective_from'])->exists()) {
            throw ValidationException::withMessages(['effective_from' => 'A version already starts on this date.']);
        }

        return [$current, $data];
    }
}
