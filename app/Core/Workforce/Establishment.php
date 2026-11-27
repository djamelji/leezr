<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * C1 (ADR-907, D07) — an ESTABLISHMENT : the legal entity of a company where people are attached (legal identifier,
 * time zone, Market subdivision). Distinct from a work LOCATION (where a shift is executed) ; a location may belong to
 * an establishment. It anchors the zone (D51, D54) and the regional rules / holidays (D53) of the places it groups.
 * Assigning an establishment to an existing contract is a contract change (amendment, C2) — never done here.
 */
class Establishment extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_establishments';

    protected $fillable = ['company_id', 'name', 'legal_identifier', 'subdivision_key', 'timezone', 'address', 'is_primary', 'archived_at',
        'convention_collective_id', 'activity_label', 'convention_justification', 'convention_scope']; // C2.1, ADR-918

    protected $casts = ['is_primary' => 'boolean', 'archived_at' => 'datetime'];

    public function scopeActive($q)
    {
        return $q->whereNull('archived_at');
    }
}
