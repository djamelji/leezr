<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-915 — the consequence of a change for one JobDomain or one Company, with its treatment :
 *  automatic            — a validated, dated provision the company did not customise : the dated engine applies it
 *                         from its date, nothing is rewritten ;
 *  legal_review         — the provision is not validated : nothing applies until the legal reviewer validates it ;
 *  company_confirmation — the company customised the item, or must choose : nothing changes without its decision ;
 *  preserved            — signed contracts, acquired rights and history : read as they were, never rewritten.
 */
class ConventionChangeImpact extends Model
{
    public const TREATMENTS = ['automatic', 'legal_review', 'company_confirmation', 'preserved'];

    protected $fillable = ['convention_change_id', 'company_id', 'jobdomain_key', 'item', 'treatment', 'effective_from', 'detail',
        'status', 'decided_by', 'decided_at'];

    protected $casts = ['detail' => 'array', 'effective_from' => 'date', 'decided_at' => 'datetime'];
}
