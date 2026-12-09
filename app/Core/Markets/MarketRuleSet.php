<?php

namespace App\Core\Markets;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketRuleSet extends Model
{
    protected $fillable = [
        'market_key',
        'domain',
        'rule_key',
        'value',
        'effective_from',
        'effective_until',
        'source',
        'reference',
        // C1 (ADR-907)
        'scope',
        'articulation',
        'review_status',
        'reviewed_value',
        'legal_reviewed_by',
        'legal_reviewed_at',
        'legal_review_note',
    ];

    public const NATIONAL = 'national';
    public const SCOPE_GUARD = 'c1_national_by_default';

    /**
     * C1 — a version scoped to a Market subdivision (region, territory) is NEVER read as a national rule : every
     * historical reader keeps seeing the national versions only ; the rule engine opts in explicitly
     * (`applicable()`), and the Platform screens list every scope (withoutGlobalScope).
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::SCOPE_GUARD, fn ($q) => $q->where($q->getModel()->getTable().'.scope', self::NATIONAL));
    }

    /** The version in force for a context : the subdivision's own version first, else the national one. */
    public static function applicable(string $marketKey, string $domain, string $ruleKey, $at = null, ?string $subdivision = null): ?self
    {
        $q = static::query()->withoutGlobalScope(self::SCOPE_GUARD)->where('market_key', $marketKey)->domain($domain)->forRule($ruleKey)->activeAt($at);
        if ($subdivision) {
            $own = (clone $q)->where('scope', $subdivision)->orderByDesc('effective_from')->first();
            if ($own) {
                return $own;
            }
        }

        return $q->where('scope', self::NATIONAL)->orderByDesc('effective_from')->first();
    }

    /** Effective review status (a validation is bound to the value it reviewed). */
    public function effectiveReviewStatus(): string
    {
        return \App\Core\Rules\RuleReviewStatus::effective($this->review_status, $this->value, $this->reviewed_value);
    }

    protected $casts = [
        'value' => 'array',
        'effective_from' => 'date',
        'effective_until' => 'date',
        'articulation' => 'array',
        'reviewed_value' => 'array', 'review_evidence' => 'array', // ADR-960
        'legal_reviewed_at' => 'datetime',
    ];

    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'market_key', 'key');
    }

    public function scopeDomain($query, string $domain)
    {
        return $query->where('domain', $domain);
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
