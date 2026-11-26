<?php

namespace App\Modules\Workforce\Functions;

use App\Core\Traits\BelongsToCompany;
use App\Core\Workforce\JobRole;
use Illuminate\Database\Eloquent\Model;

/** Lot 2 (ADR-907) — a complementary function of a person (the main position stays on the contract). */
class EmployeeFunction extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['active', 'suspended', 'ended'];

    protected $table = 'workforce_employee_functions';

    protected $fillable = ['company_id', 'employee_id', 'job_role_id', 'status', 'starts_on', 'ends_on', 'permanent', 'allowance_cents', 'currency',
        'amendment_id', 'document_id', 'reason', 'history', 'created_by', 'lock_version'];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'permanent' => 'boolean', 'allowance_cents' => 'integer', 'history' => 'array', 'lock_version' => 'integer'];

    public function jobRole()
    {
        return $this->belongsTo(JobRole::class, 'job_role_id');
    }
}
