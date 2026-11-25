<?php

namespace App\Core\Workforce;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConventionCollectiveRule extends Model
{
    protected $table = 'convention_collective_rules';

    const RULE_TYPES = [
        'contribution',
        'salary_minimum',
        'overtime',
        'seniority_bonus',
        'leave',
        'notice_period',
        'classification',
        'benefit',
        'working_time',
    ];

    const OVERRIDE_MODES = ['replace', 'supplement', 'minimum'];

    protected $fillable = [
        'convention_collective_id',
        'domain',
        'rule_type',
        'rule_key',
        'value',
        'effective_from',
        'effective_until',
        'override_mode',
        'source',
        'reference',
        'verified_at', 'population', 'derogation', // ADR-799
        'review_status', 'reviewed_value', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_note', // C1
    ];

    protected $casts = [
        'value' => 'array',
        'effective_from' => 'date',
        'effective_until' => 'date',
        'verified_at' => 'datetime', 'population' => 'array', 'derogation' => 'array',
        'reviewed_value' => 'array', 'legal_reviewed_at' => 'datetime',
    ];

    /**
     * C1 (ADR-907) — a convention rule applies only once VALIDATED by a designated legal reviewer, for the value that
     * was reviewed. Anything else is listed by the resolvers as « discarded : not validated », never applied silently.
     */
    public function effectiveReviewStatus(): string
    {
        return \App\Core\Rules\RuleReviewStatus::effective($this->review_status, $this->value, $this->reviewed_value);
    }

    public function isApplicable(): bool
    {
        return $this->effectiveReviewStatus() === \App\Core\Rules\RuleReviewStatus::VALIDATED;
    }

    // ── Relationships ──

    public function conventionCollective(): BelongsTo
    {
        return $this->belongsTo(ConventionCollective::class, 'convention_collective_id');
    }

    // ── Scopes ──

    public function scopeDomain($query, string $domain)
    {
        return $query->where('domain', $domain);
    }

    public function scopeRuleType($query, string $ruleType)
    {
        return $query->where('rule_type', $ruleType);
    }

    public function scopeActiveAt($query, $date = null)
    {
        $date ??= now();

        return $query->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $date));
    }

    public function scopeForRule($query, string $ruleKey)
    {
        return $query->where('rule_key', $ruleKey);
    }
}
