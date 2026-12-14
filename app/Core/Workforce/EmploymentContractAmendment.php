<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-867 (Workforce 6.0 phase 1) — an amendment (avenant) to a principal employment contract.
 *
 * It never rewrites the contract: its typed `changes` ({field, before, after}) apply from `effective_date`, read by
 * ContractSituation::at(). Lifecycle: draft → to_sign → signed → effective ; draft|to_sign → cancelled ;
 * signed → cancelled only before its effective date.
 */
class EmploymentContractAmendment extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_contract_amendments';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_TO_SIGN = 'to_sign';
    public const STATUS_SIGNED = 'signed';
    public const STATUS_EFFECTIVE = 'effective';
    public const STATUS_CANCELLED = 'cancelled';

    public const TYPES = ['compensation', 'working_time', 'position', 'classification', 'work_location', 'establishment', 'conditions', 'dates', 'mixed'];

    /** Fields an amendment may change, with the contract / compensation attribute they read and write. */
    public const FIELDS = [
        'weekly_hours' => 'contract', 'work_model_key' => 'contract', 'end_date' => 'contract', 'convention_collective_id' => 'contract',
        'base_salary_cents' => 'compensation', 'hourly_rate_cents' => 'compensation', 'daily_rate_cents' => 'compensation', 'compensation_type' => 'compensation',
        'job_role_id' => 'position', 'work_location_id' => 'position', 'classification' => 'terms', 'conditions' => 'terms',
        // C2 (ADR-907) — regime, classification and establishment
        'time_basis' => 'contract', 'forfait_days' => 'contract',
        'forfait_reference_start' => 'contract', 'forfait_hours_volume' => 'contract', 'forfait_hours_period' => 'contract', // Lot 4
        'professional_category' => 'contract', 'classification_coefficient' => 'contract', 'establishment_id' => 'contract',
        'category_ref_id' => 'contract', // C2.1
        'benefits' => 'compensation', // M-D.2 : benefits (in kind or cash), as the company states them
    ];

    /** C2 — contract columns frozen in `original_terms` when the first amendment is applied. */
    public const FROZEN_CONTRACT_FIELDS = ['weekly_hours', 'work_model_key', 'end_date', 'convention_collective_id', 'time_basis', 'forfait_days',
        'professional_category', 'classification_coefficient', 'establishment_id', 'category_ref_id'];

    /** Fields whose change requires the compensation right (ADR-767). */
    public const COMPENSATION_FIELDS = ['base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents', 'compensation_type', 'benefits'];

    protected $fillable = [
        'company_id', 'contract_id', 'employee_id', 'type', 'effective_date', 'status', 'changes', 'reason', 'signature_mode',
        'signature_request_id', 'document_id', 'lock_version', 'created_by', 'signed_by', 'signed_at', 'applied_at',
        'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'effective_date' => 'date',
        'changes' => 'array',
        'lock_version' => 'integer',
        'signed_at' => 'datetime',
        'applied_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmploymentContract::class, 'contract_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_TO_SIGN, self::STATUS_SIGNED], true);
    }

    /** @return string[] */
    public function changedFields(): array
    {
        // NB: `$this->changes` is Eloquent's internal dirty-tracking property — always read the column attribute.
        return array_values(array_unique(array_column($this->getAttribute('changes') ?? [], 'field')));
    }
}
