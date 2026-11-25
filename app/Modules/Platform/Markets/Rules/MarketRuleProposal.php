<?php

namespace App\Modules\Platform\Markets\Rules;

use Illuminate\Database\Eloquent\Model;

/** ADR-897 — a proposed dated version of a Market rule (pending → published | rejected | withdrawn). */
class MarketRuleProposal extends Model
{
    public const PENDING = 'pending';
    public const PUBLISHED = 'published';
    public const REJECTED = 'rejected';
    public const WITHDRAWN = 'withdrawn';

    protected $fillable = ['market_key', 'domain', 'rule_key', 'scope', 'articulation', 'value', 'effective_from', 'reference', 'status', 'proposed_by', 'decided_by', 'decided_at', 'decision_reason', 'market_rule_set_id'];

    protected $casts = ['articulation' => 'array', 'value' => 'array', 'effective_from' => 'date', 'decided_at' => 'datetime'];
}
