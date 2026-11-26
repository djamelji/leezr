<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** C2.3 (ADR-907) — a periodic workload review of an employee tracked in days (forfait). No frequency is imposed. */
class WorkloadReview extends Model
{
    use BelongsToCompany;

    public const WORKLOADS = ['adapted', 'heavy', 'excessive'];

    protected $table = 'workforce_workload_reviews';

    protected $fillable = ['company_id', 'employee_id', 'review_date', 'period_from', 'period_to', 'workload', 'rest_respected', 'balance_ok', 'notes', 'actions', 'reviewer_id'];

    protected $casts = ['review_date' => 'date', 'period_from' => 'date', 'period_to' => 'date', 'rest_respected' => 'boolean', 'balance_ok' => 'boolean'];
}
