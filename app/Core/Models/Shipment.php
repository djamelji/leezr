<?php

namespace App\Core\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shipment extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'created_by_user_id',
        'assigned_to_user_id',
        'assigned_employee_id',
        'reference',
        'status',
        'origin_address',
        'destination_address',
        'scheduled_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
        ];
    }

    // --- Status constants ---

    const STATUS_DRAFT = 'draft';
    const STATUS_PLANNED = 'planned';
    const STATUS_IN_TRANSIT = 'in_transit';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_CANCELED = 'canceled';

    const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PLANNED,
        self::STATUS_IN_TRANSIT,
        self::STATUS_DELIVERED,
        self::STATUS_CANCELED,
    ];

    const TERMINAL_STATUSES = [
        self::STATUS_DELIVERED,
        self::STATUS_CANCELED,
    ];

    /**
     * Valid transitions: current_status => [allowed_next_statuses]
     */
    const TRANSITIONS = [
        self::STATUS_DRAFT => [self::STATUS_PLANNED, self::STATUS_CANCELED],
        self::STATUS_PLANNED => [self::STATUS_IN_TRANSIT, self::STATUS_CANCELED],
        self::STATUS_IN_TRANSIT => [self::STATUS_DELIVERED, self::STATUS_CANCELED],
        self::STATUS_DELIVERED => [],
        self::STATUS_CANCELED => [],
    ];

    // --- Relationships ---

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /** ADR-956 — the PERSON the shipment is assigned to (employee, with or without an account) */
    public function assignedEmployee(): BelongsTo
    {
        return $this->belongsTo(\App\Core\Workforce\Employee::class, 'assigned_employee_id')->withoutGlobalScopes();
    }

    // --- ADR-956 : person and local time ---

    /** No one assigned : neither a person nor (legacy) an account */
    public function scopeUnassigned($q)
    {
        return $q->whereNull('assigned_employee_id')->whereNull('assigned_to_user_id');
    }

    /**
     * ADR-956 — what this account may see as « mine ». The EMPLOYEE is the reference : when a shipment has one, only its
     * CURRENT link to an account counts (same company) — the `assigned_to_user_id` mirror is a snapshot and never widens
     * access (link removed or moved = access gone, assignment kept). The mirror is used only for legacy shipments
     * assigned to a member without employee record.
     */
    public function scopeForUser($q, int $userId)
    {
        return $q->where(fn ($w) => $w
            ->where(fn ($legacy) => $legacy->whereNull('assigned_employee_id')->where('assigned_to_user_id', $userId))
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('workforce_employees')
                ->whereColumn('workforce_employees.id', 'shipments.assigned_employee_id')
                ->whereColumn('workforce_employees.company_id', 'shipments.company_id')
                ->where('workforce_employees.user_id', $userId)));
    }

    /** ADR-956 — delivered during the company's CURRENT day (its zone), not the UTC day */
    public function scopeDeliveredToday($q, int $companyId)
    {
        $day = now(\App\Core\Workforce\ShiftTime::companyZone($companyId));

        return $q->where('status', self::STATUS_DELIVERED)->whereBetween('updated_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
    }

    /** Scheduled on the company's CURRENT day, in its zone (stored instants are UTC) */
    public function scopeScheduledToday($q, int $companyId)
    {
        $zone = \App\Core\Workforce\ShiftTime::companyZone($companyId);
        $day = now($zone);

        return $q->whereBetween('scheduled_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
    }

    /** Distinct people driving the shipments of the query (person first, else the legacy account) */
    public static function distinctDrivers($q): int
    {
        return (clone $q)->where(fn ($w) => $w->whereNotNull('assigned_employee_id')->orWhereNotNull('assigned_to_user_id'))
            ->get(['assigned_employee_id', 'assigned_to_user_id'])
            ->map(fn ($s) => $s->assigned_employee_id ? 'e'.$s->assigned_employee_id : 'u'.$s->assigned_to_user_id)->unique()->count();
    }

    /** A typed time WITHOUT offset is the company's wall clock (its Market's zone) ; an explicit instant is kept */
    public static function instantFromInput(?string $value, int $companyId): ?\Carbon\Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', trim($value)) ? \Carbon\Carbon::parse($value) : \Carbon\Carbon::parse($value, \App\Core\Workforce\ShiftTime::companyZone($companyId)))->utc();
    }

    // --- Domain queries ---

    public function canTransitionTo(string $newStatus): bool
    {
        $allowed = self::TRANSITIONS[$this->status] ?? [];

        return in_array($newStatus, $allowed, true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    /**
     * Generate the next reference for a company on a given date.
     * Format: SHP-YYYYMMDD-XXXX
     */
    public static function generateReference(int $companyId, ?\DateTimeInterface $date = null): string
    {
        $date = $date ?? now();
        $dateStr = $date->format('Ymd');
        $prefix = "SHP-{$dateStr}-";

        $lastRef = static::where('company_id', $companyId)
            ->where('reference', 'like', "{$prefix}%")
            ->orderByDesc('reference')
            ->value('reference');

        if ($lastRef) {
            $lastNumber = (int) substr($lastRef, -4);
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }
}
