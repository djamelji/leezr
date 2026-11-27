<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-915 — a change detected in the catalogue (new convention, version, amendment, activity criteria, provision added
 * or changed). It never modifies a validated provision : the proposed value is kept in `after` until a legal review.
 */
class ConventionChange extends Model
{
    public const KINDS = ['new_convention', 'new_version', 'amendment', 'criteria_changed', 'rule_added', 'rule_changed'];

    protected $fillable = ['convention_collective_id', 'convention_version_id', 'convention_collective_rule_id', 'sync_run_id', 'kind',
        'rule_key', 'population_key', 'effective_from', 'before', 'after', 'status'];

    protected $casts = ['before' => 'array', 'after' => 'array', 'effective_from' => 'date'];

    public function impacts(): HasMany
    {
        return $this->hasMany(ConventionChangeImpact::class);
    }
}
