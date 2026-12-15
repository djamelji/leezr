<?php

namespace App\Core\Workforce;

use App\Company\RBAC\CompanyRole;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MF-5 — a job's MAIN access (company role). Descriptive + default access for a new account of this job ; never
 * rewrites the access of the people already in the company.
 */
class JobRoleAccess extends Model
{
    use BelongsToCompany;

    public const SOURCES = ['recommended', 'observed', 'chosen'];

    protected $table = 'company_job_roles_access';

    protected $fillable = ['company_id', 'job_role_id', 'company_role_id', 'source', 'linked_by'];

    public function jobRole(): BelongsTo
    {
        return $this->belongsTo(JobRole::class, 'job_role_id');
    }

    public function companyRole(): BelongsTo
    {
        return $this->belongsTo(CompanyRole::class, 'company_role_id');
    }
}
