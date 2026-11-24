<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\MarketRuleSet;
use Illuminate\Support\Facades\DB;

/** ADR-897 — publishing a validated proposal : the dated rule version + the proposal marked published, one transaction. */
final class MarketRuleProposalService
{
    public function transaction(callable $fn): mixed
    {
        return DB::transaction($fn);
    }

    public function publish(MarketRuleProposal $p, int $validatorId, mixed $replacedValue): MarketRuleSet
    {
        $row = MarketRuleSet::query()->create(['market_key' => $p->market_key, 'domain' => $p->domain, 'rule_key' => $p->rule_key, 'value' => $p->value,
            'effective_from' => $p->effective_from->toDateString(), 'source' => 'platform', 'reference' => $p->reference]);
        $p->update(['status' => MarketRuleProposal::PUBLISHED, 'decided_by' => $validatorId, 'decided_at' => now(), 'market_rule_set_id' => $row->id]);
        app(AuditLogger::class)->logPlatform('market_rule.version_published', 'market_rule_set', (string) $row->id, ['diffBefore' => ['value' => $replacedValue],
            'diffAfter' => ['value' => $row->value, 'effective_from' => $p->effective_from->toDateString(), 'reference' => $p->reference], 'metadata' => ['proposal_id' => $p->id, 'proposed_by' => $p->proposed_by]]);

        return $row;
    }
}
