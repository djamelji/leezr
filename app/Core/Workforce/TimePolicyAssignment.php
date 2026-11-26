<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-870 — dated assignment of a policy to the Company, a position (job role) or one employee. */
class TimePolicyAssignment extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_time_policy_assignments';

    public const SCOPES = ['company', 'job_role', 'employee'];

    protected $fillable = ['company_id', 'scope', 'scope_id', 'scope_key', 'policy_id', 'effective_from', 'effective_to', 'reason', 'created_by']; // C2.3 : scope_key = regime for scope work_model

    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date'];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(TimePolicy::class, 'policy_id');
    }
}
