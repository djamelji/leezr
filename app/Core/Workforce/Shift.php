<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    use BelongsToCompany, \App\Core\Live\HasLockVersion; // ADR-868

    protected $table = 'workforce_shifts';

    // --- Status constants ---

    const STATUS_DRAFT = 'draft';
    const STATUS_PUBLISHED = 'published';
    const STATUS_COMPLETED = 'completed';
    const STATUS_CANCELLED = 'cancelled';

    const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_PUBLISHED, self::STATUS_CANCELLED],
        self::STATUS_PUBLISHED => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_COMPLETED => [],
        self::STATUS_CANCELLED => [],
    ];

    protected $fillable = [
        'company_id',
        'employee_id',
        'replaces_shift_id',
        'schedule_template_id',
        'work_location_id',
        'job_role_id', // Lot 2 — the function exercised during the shift (main position or a complementary function)
        'template_snapshot',
        'date',
        'start_at',
        'end_at',
        'timezone',
        'status',
        'notes',
        'published_at',
        'cancelled_at',
        'cancelled_reason',
        'metadata',
    ];


    /**
     * ADR-940 — no shift after the employee's end date, whatever the path (create, copy, template, bulk, swap, move) :
     * existing ones are reported by the departure, never removed silently ; a change of other fields stays possible.
     */
    protected static function booted(): void
    {
        static::saving(function (self $shift) {
            if (! $shift->exists || $shift->isDirty(['employee_id', 'date'])) {
                $end = Employee::withoutGlobalScopes()->where('company_id', $shift->company_id)->where('id', $shift->employee_id)->value('termination_date');
                if ($end !== null && $shift->date !== null && $shift->date->toDateString() > \Carbon\Carbon::parse($end)->toDateString()) {
                    throw new \DomainException(__('departures.shift_after_exit', ['date' => \Carbon\Carbon::parse($end)->isoFormat('L')]));
                }
            }
        });
    }

    protected $casts = [
        'template_snapshot' => 'array',
        'date' => 'date',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'published_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'metadata' => 'array',
    ];

    // --- State Machine ---

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function transitionTo(string $newStatus): void
    {
        if (! $this->canTransitionTo($newStatus)) {
            throw new \DomainException(__('workforce_errors.cannot_transition_shift_from_to', ['p1' => $this->status, 'p2' => $newStatus]));
        }

        $this->status = $newStatus;
    }

    // --- Scopes ---

    public function scopeDraft($query)
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_PUBLISHED]);
    }

    public function scopeNotCancelled($query)
    {
        return $query->where('status', '!=', self::STATUS_CANCELLED);
    }

    public function scopeForDate($query, $date)
    {
        return $query->where('date', $date);
    }

    public function scopeOverlapping($query, $startAt, $endAt)
    {
        return $query->notCancelled()
            ->where('start_at', '<', $endAt)
            ->where('end_at', '>', $startAt);
    }

    // --- Relationships ---

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function scheduleTemplate()
    {
        return $this->belongsTo(ScheduleTemplate::class, 'schedule_template_id');
    }

    public function workLocation()
    {
        return $this->belongsTo(WorkLocation::class, 'work_location_id');
    }

    public function scheduledActivities()
    {
        return $this->hasMany(ScheduledActivity::class, 'shift_id');
    }

    /** Shift initial que ce shift remplace (ADR-717). */
    public function replacesShift()
    {
        return $this->belongsTo(self::class, 'replaces_shift_id');
    }

    /** Shifts de remplacement créés pour ce shift (ADR-717). */
    public function replacements()
    {
        return $this->hasMany(self::class, 'replaces_shift_id');
    }

    // --- Helpers ---

    public function plannedDurationMinutes(): int
    {
        // ADR-893 — real elapsed time (a DST night lasts 7 h or 9 h, not the wall-clock difference)
        return ShiftTime::durationMinutes($this);
    }

    public function plannedWorkMinutes(): int
    {
        $breakMinutes = $this->template_snapshot['break_duration_minutes'] ?? 0;

        return max(0, $this->plannedDurationMinutes() - $breakMinutes);
    }
}
