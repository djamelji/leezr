<?php

namespace App\Core\Workforce;

use App\Core\Models\User;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employee extends Model
{
    use BelongsToCompany, \App\Core\Live\HasLockVersion; // ADR-868

    protected $table = 'workforce_employees';

    const STATUS_ACTIVE = 'active';
    const STATUS_INACTIVE = 'inactive';
    const STATUS_ON_LEAVE = 'on_leave';
    const STATUS_SUSPENDED = 'suspended';
    const STATUS_TERMINATED = 'terminated';

    /** Workforce finalisation Lot 1 — the person's STATUS (never the contract regime, never the tracking, never the pay). */
    const WORKER_STATUSES = ['employee', 'independent', 'contractor'];

    /** An independent or a contractor invoices services : outside the salary payroll preparation. */
    public function isSalaried(): bool
    {
        return $this->workerStatus() === 'employee';
    }

    public const EMPLOYMENT_CONTRACTS = ['cdi', 'cdd', 'stage', 'alternance'];

    /**
     * ADR-910 R6 (GA-19) — the EFFECTIVE status : the declared status (employee | independent | contractor ; empty = the
     * historical « employee ») read WITH the current contract's type. An incoherent pair — a freelance contract read
     * as an employee (empty or declared), a contract of employment with an independent status — is `to_confirm` until
     * someone confirms it for that contract (recorded) : never a salary line, never paid leave, never an export by
     * default. Nothing is rewritten automatically.
     */
    public function workerStatus(): string
    {
        $declared = $this->worker_status ?: null;
        $c = $this->relationLoaded('currentContract') ? $this->currentContract : $this->currentContract()->first();
        $type = $c?->contract_type;
        $status = $declared ?? 'employee';
        $coherent = $status === 'employee' ? $type !== 'freelance' : ! in_array($type, self::EMPLOYMENT_CONTRACTS, true);
        if ($coherent) {
            return $status;
        }
        $confirmed = ($this->metadata ?? [])['worker_status_confirmation'] ?? null;

        return $confirmed && (int) ($confirmed['contract_id'] ?? 0) === (int) $c?->id && ($confirmed['status'] ?? null) === $status ? $status : 'to_confirm';
    }

    const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
        self::STATUS_ON_LEAVE,
        self::STATUS_SUSPENDED,
        self::STATUS_TERMINATED,
    ];

    const TRANSITIONS = [
        self::STATUS_INACTIVE => [self::STATUS_ACTIVE],
        self::STATUS_ACTIVE => [self::STATUS_ON_LEAVE, self::STATUS_SUSPENDED, self::STATUS_TERMINATED],
        self::STATUS_ON_LEAVE => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_SUSPENDED => [self::STATUS_ACTIVE, self::STATUS_TERMINATED],
        self::STATUS_TERMINATED => [self::STATUS_ACTIVE], // ADR-940 : rehire on the same file (DepartureService::rehire only)
    ];

    protected $fillable = [
        'company_id',
        'user_id',
        'employee_number',
        'first_name',
        'last_name',
        'email',
        'phone',
        'hire_date',
        'termination_date',
        'status',
        'worker_status', // Lot 1 — employee | independent | contractor (null = employee, the historical meaning)
        'preparatory_at',
        'metadata',
        'department_id',
        'job_role_id',
        'manager_id',
    ];

    protected $casts = [
        'hire_date' => 'date',
        'termination_date' => 'date',
        'metadata' => 'array',
        'preparatory_at' => 'datetime',
    ];

    // ── Relationships ──

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function jobRole(): BelongsTo
    {
        return $this->belongsTo(JobRole::class, 'job_role_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class, 'employee_id');
    }

    public function currentContract(): HasOne
    {
        return $this->hasOne(EmploymentContract::class, 'employee_id')
            ->where('is_current', true);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class, 'employee_id');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'employee_id');
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalanceCache::class, 'employee_id');
    }

    public function shifts()
    {
        return $this->hasMany(\App\Core\Workforce\Shift::class, 'employee_id');
    }

    public function timesheetPeriods()
    {
        return $this->hasMany(\App\Core\Workforce\TimesheetPeriod::class, 'employee_id');
    }

    public function payrollLines()
    {
        return $this->hasMany(\App\Core\Workforce\PayrollLine::class, 'employee_id');
    }

    public function ytdSnapshots()
    {
        return $this->hasMany(\App\Core\Workforce\PayrollYtdSnapshot::class, 'employee_id');
    }

    // ── State Machine ──

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::TRANSITIONS[$this->status] ?? []);
    }

    public function transitionTo(string $newStatus): void
    {
        if (! $this->canTransitionTo($newStatus)) {
            throw new \DomainException(__('workforce_errors.cannot_transition_employee_from_to', ['p1' => $this->status, 'p2' => $newStatus]));
        }

        $this->status = $newStatus;
    }

    // ── Accessors ──

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    // ── Scopes ──

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * ADR-796.1 — a PREPARATORY record (recruit not yet integrated) : inactive record created for an
     * onboarding file. It stops being preparatory as soon as HR activates it (status leaves `inactive`).
     */
    public function isPreparatory(): bool
    {
        return $this->status === self::STATUS_INACTIVE && $this->preparatory_at !== null;
    }

    /** ADR-796.1 — excludes preparatory records from operational populations (documents, requirements). */
    public function scopeOperational($query)
    {
        return $query->where(fn ($q) => $q->whereNull('preparatory_at')->orWhere('status', '!=', self::STATUS_INACTIVE));
    }

    public function scopeNotTerminated($query)
    {
        return $query->where('status', '!=', self::STATUS_TERMINATED);
    }

    public function scopeInDepartment($query, int $departmentId)
    {
        return $query->where('department_id', $departmentId);
    }

    // ── Business Methods ──

    /**
     * Resolve effective hourly rate in cents using fallback hierarchy:
     * 1. Explicit hourly_rate_cents on current compensation
     * 2. Derived from monthly: base_salary / (weekly_hours × 52/12)
     * 3. Derived from daily: daily_rate / (weekly_hours / 5)
     * 4. Fallback to jobRole.default_hourly_rate_cents
     * 5. null → anomaly in payroll
     */
    public function effectiveHourlyRateCents(): ?int
    {
        $contract = $this->currentContract;
        if (! $contract) {
            return $this->jobRole?->default_hourly_rate_cents;
        }

        $compensation = $contract->currentCompensation;
        if (! $compensation) {
            return $this->jobRole?->default_hourly_rate_cents;
        }

        // (a) Explicit hourly rate
        if ($compensation->hourly_rate_cents !== null) {
            return $compensation->hourly_rate_cents;
        }

        $weeklyHours = (float) ($contract->weekly_hours ?? 35);

        if ($weeklyHours <= 0) {
            return $this->jobRole?->default_hourly_rate_cents;
        }

        $type = $compensation->compensation_type ?? 'monthly';

        // (b) Monthly → derive hourly
        if ($type === 'monthly' && $compensation->base_salary_cents > 0) {
            $monthlyHours = $weeklyHours * 52 / 12;

            return (int) round($compensation->base_salary_cents / $monthlyHours);
        }

        // (c) Daily → derive hourly
        if ($type === 'daily' && $compensation->daily_rate_cents !== null && $compensation->daily_rate_cents > 0) {
            $hoursPerDay = $weeklyHours / 5;

            return (int) round($compensation->daily_rate_cents / $hoursPerDay);
        }

        // (d) Fallback to job role
        return $this->jobRole?->default_hourly_rate_cents;
    }
}
