<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Traits\BelongsToCompany;
use App\Core\Workforce\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-903 — a presence incident : a FACT (nature `type`), its TREATMENT (`status`) and, once decided, its final
 * QUALIFICATION — three separate things. Never deleted ; the detector never overrides a human decision.
 */
class PresenceIncident extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_presence_incidents';

    public const TYPES = ['not_arrived', 'presumed_absence', 'late_arrival', 'early_departure', 'missing_clock_out', 'unplanned_work', 'leave_presence_conflict'];

    public const STATUS_DETECTED = 'detected';

    public const STATUS_AWAITING_JUSTIFICATION = 'awaiting_justification';

    public const STATUS_AWAITING_DECISION = 'awaiting_decision';

    public const STATUS_REGULARISED = 'regularised';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_DISMISSED = 'dismissed';

    public const OPEN = [self::STATUS_DETECTED, self::STATUS_AWAITING_JUSTIFICATION, self::STATUS_AWAITING_DECISION];

    public const CLOSED = [self::STATUS_REGULARISED, self::STATUS_CONFIRMED, self::STATUS_DISMISSED];

    /** Final qualifications a manager may choose, per nature (P0 : conservative, no pay consequence is derived). */
    public const QUALIFICATIONS = [
        // C3 (ADR-907) — `partial_absence` : the missing window becomes a TYPED absence (the leave engine, with hours) ;
        // the fact stays visible (I3), the worked time is never touched (I1). Never chosen automatically.
        'not_arrived' => ['partial_absence', 'justified_absence', 'unjustified_absence', 'forgotten_punch', 'no_follow_up'],
        'presumed_absence' => ['partial_absence', 'justified_absence', 'unjustified_absence', 'forgotten_punch', 'no_follow_up'],
        'late_arrival' => ['partial_absence', 'justified', 'unjustified', 'forgotten_punch', 'no_follow_up'],
        'early_departure' => ['partial_absence', 'justified', 'unjustified', 'forgotten_punch', 'no_follow_up'],
        'missing_clock_out' => ['forgotten_punch', 'no_follow_up'],
        'unplanned_work' => ['justified', 'unjustified', 'no_follow_up'],
        'leave_presence_conflict' => ['presence_confirmed', 'leave_confirmed', 'no_follow_up'],
    ];

    protected $fillable = [
        'company_id', 'employee_id', 'shift_id', 'time_entry_id', 'leave_request_id', 'local_date', 'dedupe_key', 'type', 'status', 'qualification',
        'severity', 'minutes', 'expected_start', 'expected_end', 'timezone', 'expected_at', 'observed_at', 'fact_active', 'blocks_timesheet',
        'policy_snapshot', 'detected_at', 'last_evaluated_at', 'resolved_at', 'responsible_user_id', 'justification_kind', 'justification', 'justification_document',
        'proposed_clock_in', 'proposed_clock_out', 'justified_by_user_id', 'justified_at', 'decision_reason', 'decided_by_user_id', 'decided_at',
        'employee_reminded_at', 'manager_alerted_at', 'absence_alerted_at', 'escalated_at', 'lock_version',
    ];

    protected $casts = [
        'local_date' => 'date', 'expected_start' => 'datetime', 'expected_end' => 'datetime', 'expected_at' => 'datetime', 'observed_at' => 'datetime',
        'fact_active' => 'boolean', 'blocks_timesheet' => 'boolean', 'policy_snapshot' => 'array', 'justification_document' => 'array', 'detected_at' => 'datetime', 'last_evaluated_at' => 'datetime',
        'resolved_at' => 'datetime', 'proposed_clock_in' => 'datetime', 'proposed_clock_out' => 'datetime', 'justified_at' => 'datetime', 'decided_at' => 'datetime',
        'employee_reminded_at' => 'datetime', 'manager_alerted_at' => 'datetime', 'absence_alerted_at' => 'datetime', 'escalated_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PresenceIncidentEvent::class, 'incident_id')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Has a person (employee or manager) already acted on it ? Then the detector only records events. */
    public function humanTouched(): bool
    {
        return $this->justified_at !== null || $this->decided_at !== null || $this->status === self::STATUS_AWAITING_JUSTIFICATION;
    }
}
