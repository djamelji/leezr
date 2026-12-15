<?php

namespace App\Core\Jobdomains;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MF-5 — the CANONICAL identity of a trade role (« Rôle du métier »), stable across preset versions. It does not copy
 * what the engines own : it LINKS them explicitly —
 *   - `function_key` : the job function of the trade's organization preset (identity, activities, requirements, contracts) ;
 *   - `access_role_key` : the MAIN access proposed for the role, a role of the trade's RBAC preset (several trade roles may
 *     share one access ; complementary or individual grants stay possible in the company).
 * Each link carries its origin : `confirmed` (decided by Platform) or `proposed` (a migration suggestion, by key, never a
 * permanent authority until confirmed). `kind` : professional (a job : may carry a contract, requirements…) or
 * administrative (access only : owner, external accountant — no contract, population or qualification is ever required).
 */
class JobdomainRole extends Model
{
    public const KINDS = ['professional', 'administrative'];

    public const LINKS = ['confirmed', 'proposed'];

    protected $fillable = ['jobdomain_id', 'key', 'label', 'kind', 'function_key', 'function_link', 'access_role_key', 'access_link', 'sort', 'created_by', 'updated_by'];

    public function jobdomain(): BelongsTo
    {
        return $this->belongsTo(Jobdomain::class);
    }
}
