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
 */
class MarketRulesController
{
    public function index(string $marketKey): JsonResponse
    {
        Market::query()->where('key', $marketKey)->firstOrFail();
        $rows = MarketRuleSet::query()->where('market_key', $marketKey)->orderBy('domain')->orderBy('rule_key')->orderByDesc('effective_from')->get();
        $today = now()->toDateString();

        return response()->json(['rules' => $rows->groupBy(fn ($r) => $r->domain.'|'.$r->rule_key)->map(function ($versions) use ($today) {
            $inForce = $versions->first(fn ($v) => $v->effective_from->toDateString() <= $today && (! $v->effective_until || $v->effective_until->toDateString() >= $today));

            return ['domain' => $versions->first()->domain, 'rule_key' => $versions->first()->rule_key, 'in_force_id' => $inForce?->id,
                'versions' => $versions->map(fn ($v) => ['id' => $v->id, 'value' => $v->value, 'effective_from' => $v->effective_from->toDateString(),
                    'effective_until' => $v->effective_until?->toDateString(), 'source' => $v->source, 'reference' => $v->reference,
                    'state' => $v->id === $inForce?->id ? 'in_force' : ($v->effective_from->toDateString() > $today ? 'scheduled' : 'past')])->values()];
        })->values(), 'companies' => Company::query()->where('market_key', $marketKey)->count()]);
    }

    /** Impact of a new version (no write): companies concerned and the version it replaces. */
    public function simulate(Request $request, string $marketKey): JsonResponse
    {
        [$current, $data] = $this->validated($request, $marketKey);

        return response()->json(['companies' => Company::query()->where('market_key', $marketKey)->count(), 'replaces' => $current?->value, 'new' => $data['value'], 'effective_from' => $data['effective_from']]);
    }

    public function publish(Request $request, string $marketKey): JsonResponse
    {
        [$current, $data] = $this->validated($request, $marketKey);
        $row = MarketRuleSet::query()->create(['market_key' => $marketKey, 'domain' => $data['domain'], 'rule_key' => $data['rule_key'], 'value' => $data['value'],
            'effective_from' => $data['effective_from'], 'source' => 'platform', 'reference' => $data['reference']]);
        app(AuditLogger::class)->logPlatform('market_rule.version_published', 'market_rule_set', (string) $row->id, ['diffBefore' => ['value' => $current?->value], 'diffAfter' => ['value' => $row->value, 'effective_from' => $data['effective_from'], 'reference' => $data['reference']]]);

        return response()->json(['id' => $row->id], 201);
    }

    private function validated(Request $request, string $marketKey): array
    {
        Market::query()->where('key', $marketKey)->firstOrFail();
        $data = $request->validate(['domain' => 'required|string|max:40', 'rule_key' => 'required|string|max:80', 'value' => 'required|array',
            'effective_from' => 'required|date|after:today', 'reference' => 'required|string|max:255']);
        $current = MarketRuleSet::query()->where('market_key', $marketKey)->where('domain', $data['domain'])->where('rule_key', $data['rule_key'])->activeAt(now())->orderByDesc('effective_from')->first();
        if (! $current) {
            throw ValidationException::withMessages(['rule_key' => 'Only a new version of an existing rule can be published here.']);
        }
        if (array_keys($data['value']) !== array_keys((array) $current->value)) {
            throw ValidationException::withMessages(['value' => 'The new version must keep the structure of the rule ('.implode(', ', array_keys((array) $current->value)).').']);
        }
        if (MarketRuleSet::query()->where('market_key', $marketKey)->where('domain', $data['domain'])->where('rule_key', $data['rule_key'])->whereDate('effective_from', $data['effective_from'])->exists()) {
            throw ValidationException::withMessages(['effective_from' => 'A version already starts on this date.']);
        }

        return [$current, $data];
    }
}
