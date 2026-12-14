<?php

namespace App\Core\Markets;

use App\Core\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Market extends Model
{
    protected $fillable = [
        'key',
        'name',
        'currency',
        'vat_rate_bps',
        'locale',
        'timezone',
        'admitted_timezones', // C1 (ADR-907, D52)
        'dial_code',
        'flag_code',
        'flag_svg',
        'is_active',
        'is_default',
        'is_eu',
        'recovery_window_days', // P4-a (D-P4-1) : null → config default
        'sort_order',
    ];

    protected $casts = [
        'vat_rate_bps' => 'integer',
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'is_eu' => 'boolean',
        'sort_order' => 'integer',
        'recovery_window_days' => 'integer',
        'admitted_timezones' => 'array',
    ];

    /** C1 (D52) — the zones a place of this Market may use : its default zone plus the declared ones. */
    public function admittedZones(): array
    {
        return array_values(array_unique(array_filter([$this->timezone, ...($this->admitted_timezones ?? [])])));
    }

    public function legalStatuses(): HasMany
    {
        return $this->hasMany(LegalStatus::class, 'market_key', 'key');
    }

    public function languages(): BelongsToMany
    {
        return $this->belongsToMany(Language::class, 'market_language', 'market_key', 'language_key', 'key', 'key')
            ->withTimestamps();
    }

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class, 'market_key', 'key');
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(TranslationOverride::class, 'market_key', 'key');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
