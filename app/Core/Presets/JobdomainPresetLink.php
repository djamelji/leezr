<?php

namespace App\Core\Presets;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-793 (L3) — a JobDomain RECOMMENDS a preset family (optionally for one market). Never applied by itself.
 *
 * ADR-915 — a recommendation may be CONDITIONAL : for one convention, one territory (market subdivision), some
 * professional categories, between two effective dates. An unconditional link (`condition_key` '') is the JobDomain's
 * baseline ; the configuration resolver keeps, per kind, the most specific link matching the company's situation.
 * The convention's content itself is never copied here : the link only names a preset family.
 */
class JobdomainPresetLink extends Model
{
    protected $fillable = ['jobdomain_key', 'market_key', 'kind', 'family_key', 'pinned_version', 'sort_order',
        'convention_collective_id', 'subdivision_key', 'categories', 'effective_from', 'effective_until'];

    protected $casts = ['pinned_version' => 'integer', 'convention_collective_id' => 'integer', 'categories' => 'array',
        'effective_from' => 'date', 'effective_until' => 'date'];

    protected static function booted(): void
    {
        static::saving(function (self $l) {
            $cats = array_values(array_unique(array_filter(array_map(fn ($c) => mb_strtolower(trim((string) $c)), (array) ($l->categories ?? [])))));
            sort($cats);
            $l->categories = $cats ?: null;
            $l->condition_key = self::conditionKey($l->convention_collective_id, $l->subdivision_key, $cats, $l->effective_from?->toDateString());
        });
    }

    public static function conditionKey(?int $conventionId, ?string $subdivision, array $categories, ?string $from): string
    {
        $parts = array_filter(['cc' => $conventionId, 'sub' => $subdivision, 'cat' => $categories ? implode(',', $categories) : null, 'from' => $from]);

        return $parts === [] ? '' : http_build_query($parts);
    }

    public function scopeUnconditional($query)
    {
        return $query->where('condition_key', '');
    }

    /** number of conditions the link sets (the more, the more specific) */
    public function specificity(): int
    {
        return (int) ($this->convention_collective_id !== null) + (int) ($this->subdivision_key !== null) + (int) ! empty($this->categories);
    }
}
