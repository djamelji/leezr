<?php

namespace App\Core\Workforce;

use App\Core\Markets\Market;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConventionCollective extends Model
{
    protected $table = 'convention_collectives';

    protected $fillable = [
        'idcc',
        'short_name',
        'full_name',
        'market_key',
        'brochure_number',
        'is_active',
        'metadata',
        'scope_description', 'legal_source_url', 'version_label', 'effective_from', 'effective_until', 'verified_at', // ADR-799
        'activity_criteria', 'source_ref', // ADR-915
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'metadata' => 'array',
        'activity_criteria' => 'array',
        'effective_from' => 'date', 'effective_until' => 'date', 'verified_at' => 'datetime',
    ];

    // ── Relationships ──

    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class, 'market_key', 'key');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(ConventionCollectiveRule::class, 'convention_collective_id');
    }

    /** ADR-915 — the traceable versions and amendments of the text, as found at the official source. */
    public function versions(): HasMany
    {
        return $this->hasMany(\App\Modules\Workforce\Conventions\ConventionVersion::class, 'convention_collective_id');
    }

    // ── Scopes ──

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForMarket($query, string $marketKey)
    {
        return $query->where('market_key', $marketKey);
    }

    public function scopeByIdcc($query, string $idcc)
    {
        return $query->where('idcc', $idcc);
    }
}
