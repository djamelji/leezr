<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompensationPlan extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_compensation_plans';

    const PAY_FREQUENCIES = ['monthly', 'biweekly', 'weekly'];

    const COMPENSATION_TYPES = ['monthly', 'hourly', 'daily', 'piece', 'mixed']; // Lot 1 : piece = per act only, mixed = fixed + acts

    protected $fillable = [
        'company_id',
        'contract_id',
        'compensation_type',
        'base_salary_cents',
        'hourly_rate_cents',
        'daily_rate_cents',
        'currency',
        'pay_frequency',
        'overtime_rate_bps',
        'effective_from',
        'effective_until',
        'metadata',
        'benefits', // M-D.2 : the company's benefits (BenefitLines), frozen into each payroll's snapshot
    ];

    protected $casts = [
        'base_salary_cents' => 'integer',
        'hourly_rate_cents' => 'integer',
        'daily_rate_cents' => 'integer',
        'overtime_rate_bps' => 'integer',
        'effective_from' => 'date',
        'effective_until' => 'date',
        'metadata' => 'array',
        'benefits' => 'array',
    ];

    // ── Relationships ──

    public function contract(): BelongsTo
    {
        return $this->belongsTo(EmploymentContract::class, 'contract_id');
    }

    // ── Scopes ──

    public function scopeActiveAt($query, $date = null)
    {
        $date ??= now();

        return $query->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $date));
    }

    // ── Accessors ──

    public function getBaseSalaryAttribute(): float
    {
        return $this->base_salary_cents / 100;
    }

    /**
     * ADR-924 — where the contractual overtime rate comes from. `explicit` : entered on purpose (an authorised parameter) ;
     * `not_established` : nothing was entered — the column holds 0, never an assumed 25 % ; `legacy` : a plan written before
     * ADR-924 (the former silent default cannot be told apart from an entered value) — preserved as is, shown as unverified.
     */
    public function overtimeRateStatus(): string
    {
        return (string) (($this->metadata ?? [])['overtime_rate']['status'] ?? 'legacy');
    }

    /** The contractual rate in basis points, or null when none was established (never a default). */
    public function establishedOvertimeRateBps(): ?int
    {
        return $this->overtimeRateStatus() === 'not_established' ? null : (int) $this->overtime_rate_bps;
    }

    /** Metadata marking the rate's provenance (kept when an amendment opens a new plan). */
    public static function overtimeRateMetadata(?int $bps): array
    {
        return ['overtime_rate' => ['status' => $bps === null ? 'not_established' : 'explicit']];
    }

    public function getOvertimeRateAttribute(): ?float
    {
        $bps = $this->establishedOvertimeRateBps();

        return $bps === null ? null : $bps / 10000;
    }
}
