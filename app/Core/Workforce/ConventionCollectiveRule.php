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
        'night_work', // ADR-927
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
        'population_key', 'annex', // C2.1
        'review_status', 'reviewed_value', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_note', // C1
    ];

    protected $casts = [
        'value' => 'array',
        'effective_from' => 'date',
        'effective_until' => 'date',
        'verified_at' => 'datetime', 'population' => 'array', 'derogation' => 'array',
        'reviewed_value' => 'array', 'legal_reviewed_at' => 'datetime', 'review_evidence' => 'array', // ADR-960
    ];

    /**
     * C1 (ADR-907) — a convention rule applies only once VALIDATED by a designated legal reviewer, for the value that
     * was reviewed. Anything else is listed by the resolvers as « discarded : not validated », never applied silently.
     */
    /** C2.1 — dimensions a provision may target (anything else in `population` is refused). */
    public const POPULATION_DIMENSIONS = ['categories', 'work_models', 'time_bases', 'staff_groups', 'night_work', 'sub_sectors', 'territories', 'driving_jobs']; // ADR-927 / ADR-928 : + staff, night clause, sub-sector, territory

    protected static function booted(): void
    {
        // the canonical population key is derived, never typed : '' = the general provision (everyone)
        static::saving(function (self $r) {
            $r->population = self::normalizePopulation($r->population);
            $r->population_key = self::populationKey($r->population);
        });
    }

    /** @return array<string, list<string>>|null */
    public static function normalizePopulation(mixed $population): ?array
    {
        if (! is_array($population)) {
            return null;
        }
        $unknown = array_diff(array_keys($population), self::POPULATION_DIMENSIONS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown population dimension : '.implode(', ', $unknown));
        }
        $out = [];
        foreach (self::POPULATION_DIMENSIONS as $d) {
            $v = array_values(array_unique(array_filter(array_map(fn ($x) => mb_strtolower(trim((string) $x)), (array) ($population[$d] ?? [])), fn ($x) => $x !== '')));
            sort($v);
            if ($v !== []) {
                $out[$d] = $v;
            }
        }

        return $out === [] ? null : $out;
    }

    public static function populationKey(?array $population): string
    {
        $population = self::normalizePopulation($population);
        if ($population === null) {
            return '';
        }

        return implode(';', array_map(fn ($d) => $d.'='.implode(',', $population[$d]), array_keys($population)));
    }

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
