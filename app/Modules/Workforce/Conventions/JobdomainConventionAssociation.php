<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Workforce\ConventionCollective;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-938 — a Platform decision on a convention for a trade's activity (or the whole trade : activity_code = '').
 * `include` adds a justified candidate, `exclude` removes one. Never a legal ruling : the company confirms.
 */
class JobdomainConventionAssociation extends Model
{
    public const DECISIONS = ['include', 'exclude'];

    /** conditions of relevance the Platform may state (shown to the company, never evaluated silently) */
    public const CONDITION_KEYS = ['real_activity', 'subsector', 'establishment', 'territory', 'population'];

    protected $fillable = ['jobdomain_key', 'market_key', 'activity_code', 'convention_collective_id', 'decision', 'justification', 'conditions', 'evidence_snapshot', 'decided_by'];

    protected $casts = ['conditions' => 'array', 'evidence_snapshot' => 'array', 'convention_collective_id' => 'integer'];

    public function convention(): BelongsTo
    {
        return $this->belongsTo(ConventionCollective::class, 'convention_collective_id');
    }
}
