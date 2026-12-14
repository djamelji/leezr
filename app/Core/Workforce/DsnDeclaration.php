<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DsnDeclaration — persists a DSN (Déclaration Sociale Nominative) export.
 *
 * Lifecycle: draft → validated → exported → submitted → accepted|rejected
 * - draft: payload built but not yet validated
 * - validated: payload passed DsnValidator checks
 * - exported: file written to storage, ready for transmission
 * - submitted: sent to gateway (net-entreprises or stub)
 * - accepted: gateway confirmed receipt
 * - rejected: gateway rejected the declaration
 *
 * Immutable after submitted — no updates allowed once status >= submitted.
 *
 * ADR-981 (lot E) — a declaration is never deleted nor erased to be replaced : a new one is linked to it (supersedes_id)
 * and the old one keeps its business status and every proof, with superseded_at set (DsnSupersession). One current
 * declaration per company and run (superseded_at NULL), enforced by the database (migration 2027_01_16_000100).
 *
 * Sprint 6.4 — ADR-522, Sprint 6.5 — ADR-523
 */
class DsnDeclaration extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_dsn_declarations';

    const STATUS_DRAFT = 'draft';
    const STATUS_VALIDATED = 'validated';
    const STATUS_EXPORTED = 'exported';
    const STATUS_SUBMITTED = 'submitted';
    const STATUS_ACCEPTED = 'accepted';
    const STATUS_REJECTED = 'rejected';

    /** M-D.1 — sent perhaps, no conclusive answer : blocks the run like a polling timeout (ADR-981) */
    const GATEWAY_TRANSMISSION_UNCERTAIN = 'transmission_uncertain';

    /** M-D.1 — a Null / file gateway : never an organisation ; its « accepted » is a simulated acceptance */
    const ENVIRONMENT_SIMULATION = 'simulation';

    const GATEWAY_SIMULATED_ACCEPTED = 'simulated_accepted';

    protected $fillable = [
        'company_id',
        'payroll_run_id',
        'declaration_type',
        'period_month',
        'status',
        'payload_hash',
        'file_path',
        'validation_errors',
        'payload_snapshot',
        'generated_by',
        'generated_at',
        'exported_by',
        'exported_at',
        'submission_reference',
        'submitted_by',
        'submitted_at',
        // Gateway tracking (Sprint 7.1 — ADR-529)
        'gateway_driver',
        'gateway_environment',
        'technical_receipt_path',
        'business_report_path',
        'gateway_status',
        'gateway_error_code',
        'gateway_error_message',
        'gateway_metadata',
        'last_polled_at',
        'next_poll_at',
        'attempt_count',
    ];

    /**
     * ADR-978 — the declared DSN (NIR, names, pay and tax of every employee) never leaves in a response : no screen reads
     * it, the official file is its own export (with its own rights). It stays readable by the code (pre-submission check).
     */
    protected $hidden = ['payload_snapshot', 'current_run_key']; // ADR-981 : the uniqueness key is technical, never served

    /** ADR-978 — the validation messages leave without an identifier value (see DsnValidator::withoutIdentifierValues) */
    public function toArray()
    {
        $array = parent::toArray();
        if (is_array($array['validation_errors'] ?? null)) {
            $array['validation_errors'] = \App\Core\Workforce\Dsn\DsnValidator::withoutIdentifierValues($array['validation_errors']);
        }

        return $array;
    }

    /** M-D.1 — simulation / sandbox / production, from the row */
    protected $appends = ['transmission_kind'];

    protected $casts = [
        'validation_errors' => 'array',
        'payload_snapshot' => 'array',
        'generated_at' => 'datetime',
        'exported_at' => 'datetime',
        'submitted_at' => 'datetime',
        // Gateway tracking (Sprint 7.1 — ADR-529)
        'gateway_metadata' => 'array',
        'last_polled_at' => 'datetime',
        'next_poll_at' => 'datetime',
        'attempt_count' => 'integer',
        'superseded_at' => 'datetime', // ADR-981
    ];

    // --- Boot: enforce immutability when submitted/accepted/rejected ---

    /**
     * Fields that can be updated on submitted declarations during
     * the gateway polling lifecycle. Core payload fields remain immutable.
     *
     * Sprint 7.3 — ADR-531
     */
    private const GATEWAY_TRACKING_FIELDS = [
        'status',
        'gateway_status',
        'gateway_error_code',
        'gateway_error_message',
        'gateway_metadata',
        'technical_receipt_path',
        'business_report_path',
        'last_polled_at',
        'next_poll_at',
        'attempt_count',
    ];

    protected static function boot()
    {
        parent::boot();

        static::updating(function (self $declaration) {
            $original = $declaration->getOriginal('status');
            $immutableStatuses = [self::STATUS_SUBMITTED, self::STATUS_ACCEPTED, self::STATUS_REJECTED];

            if (! in_array($original, $immutableStatuses, true)) {
                return; // Pre-submission statuses are fully mutable
            }

            $dirty = array_keys($declaration->getDirty());

            // Submitted: allow gateway tracking fields + status→accepted/rejected
            if ($original === self::STATUS_SUBMITTED) {
                $disallowed = array_diff($dirty, self::GATEWAY_TRACKING_FIELDS);

                if (! empty($disallowed)) {
                    throw new \RuntimeException(
                        'Cannot update DsnDeclaration: fields [' . implode(', ', $disallowed)
                        . '] are immutable after submission.'
                    );
                }

                // If status is changing, validate the transition
                if (in_array('status', $dirty, true)) {
                    $newStatus = $declaration->getAttribute('status');
                    if (! in_array($newStatus, [self::STATUS_ACCEPTED, self::STATUS_REJECTED], true)) {
                        throw new \RuntimeException(
                            "Cannot transition DsnDeclaration from 'submitted' to '{$newStatus}'."
                        );
                    }
                }

                return; // All dirty fields are allowed
            }

            // Accepted/Rejected: fully immutable
            throw new \RuntimeException(
                "Cannot update DsnDeclaration: record is {$original} and immutable."
            );
        });
    }

    // --- Relationships ---

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function generatedByUser(): BelongsTo
    {
        return $this->belongsTo(\App\Core\Models\User::class, 'generated_by');
    }

    public function exportedByUser(): BelongsTo
    {
        return $this->belongsTo(\App\Core\Models\User::class, 'exported_by');
    }

    public function submittedByUser(): BelongsTo
    {
        return $this->belongsTo(\App\Core\Models\User::class, 'submitted_by');
    }

    /** ADR-981 — the declaration this one replaces */
    public function predecessor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id')->withoutGlobalScopes();
    }

    /** ADR-981 — the declaration that replaced this one (one at most) */
    public function successor(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(self::class, 'supersedes_id')->withoutGlobalScopes();
    }

    // --- State machine ---

    public function canTransitionTo(string $newStatus): bool
    {
        $transitions = [
            self::STATUS_DRAFT => [self::STATUS_VALIDATED],
            self::STATUS_VALIDATED => [self::STATUS_EXPORTED],
            self::STATUS_EXPORTED => [self::STATUS_SUBMITTED],
            self::STATUS_SUBMITTED => [self::STATUS_ACCEPTED, self::STATUS_REJECTED],
            self::STATUS_ACCEPTED => [],
            self::STATUS_REJECTED => [],
        ];

        return in_array($newStatus, $transitions[$this->status] ?? [], true);
    }

    public function transitionTo(string $newStatus): void
    {
        if (! $this->canTransitionTo($newStatus)) {
            throw new \DomainException(__('workforce_errors.cannot_transition_dsndeclaration_from_to', ['p1' => $this->status, 'p2' => $newStatus]));
        }

        $this->status = $newStatus;
    }

    // --- Helpers ---

    public function hasValidationErrors(): bool
    {
        return ! empty($this->validation_errors);
    }

    public function isExported(): bool
    {
        return $this->status === self::STATUS_EXPORTED;
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_ACCEPTED, self::STATUS_REJECTED], true);
    }

    /**
     * Can this declaration be regenerated (replaced by a new export)?
     *
     * Allowed: draft, validated, exported, rejected
     * Blocked: submitted, accepted (immutable after submission)
     *
     * Sprint 6.6 — ADR-524
     */
    public function canRegenerate(): bool
    {
        return ! $this->isSuperseded() && in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_VALIDATED,
            self::STATUS_EXPORTED,
            self::STATUS_REJECTED,
        ], true);
    }

    // --- ADR-981 : replacement ---

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * Was this declaration ever handed to a gateway ? Read from what the code records, never assumed from the status alone :
     * a submission (date, reference), a gateway answer or receipt, a counted attempt, or an audited submission attempt that
     * reached the gateway (a pre-flight refusal sends nothing). Before ADR-981, dsn:retry-rejected put a rejected declaration
     * back to « exported » and erased its gateway columns, but never submitted_at : that row still answers true.
     */
    public function hasTransmissionTrace(): bool
    {
        if ($this->submitted_at !== null || filled($this->submission_reference) || filled($this->gateway_status)
            || filled($this->technical_receipt_path) || filled($this->business_report_path) || (int) $this->attempt_count > 0) {
            return true;
        }

        return $this->exists && \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()
            ->where('company_id', $this->company_id)->where('target_type', 'dsn_declaration')->where('target_id', (string) $this->id)
            ->where('action', 'dsn_declaration.submit_attempt')->get(['metadata'])
            ->contains(fn ($log) => ($log->metadata['result'] ?? null) !== 'preflight_failed');
    }

    /**
     * Regenerating it must create a NEW declaration linked to it (never in place) : it was rejected, or it shows a past
     * transmission. Draft / validated / exported declarations never transmitted are still regenerated in place.
     */
    public function mustBeSuperseded(): bool
    {
        return $this->status === self::STATUS_REJECTED || $this->hasTransmissionTrace();
    }

    /**
     * ADR-981 — the gateway's answer is UNKNOWN : the polling gave up (72 h, « poll_timeout ») and marked it rejected, while
     * Net-Entreprises may have accepted it. Also a row reset before ADR-981 whose audited reset recorded that timeout.
     * While it stands, nothing replaces it and nothing of its run is submitted (a second filing) — no reliable way to lift
     * it exists yet (backlog, before real transmissions open).
     */
    public function hasUncertainOutcome(): bool
    {
        // M-D.2 — an uncertain outcome lasts until it is ESTABLISHED : an explicit answer of the organisation (the row
        // leaves the uncertain state) or a controlled resolution with its proof, recorded in the append-only history
        if ($this->outcomeResolved() || $this->simulatedTimeout()) {
            return false; // M-D.2 : established, or a simulation that « timed out » (it reached no organisation)
        }
        if (in_array($this->gateway_status, ['poll_timeout', self::GATEWAY_TRANSMISSION_UNCERTAIN], true)) {
            return true;
        }

        return $this->exists && \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()
            ->where('company_id', $this->company_id)->where('target_type', 'dsn_declaration')->where('target_id', (string) $this->id)
            ->where('action', 'dsn_declaration.retry_rejected')->get(['metadata'])
            ->contains(fn ($log) => ($log->metadata['previous_gateway_status'] ?? null) === 'poll_timeout');
    }

    /** M-D.2 — the outcome is established : a controlled resolution, or a late explicit answer of the organisation */
    public function outcomeResolved(): bool
    {
        return $this->establishedOutcome() !== null;
    }

    /**
     * M-D.2 — what the history establishes about a declaration whose outcome was uncertain : 'received' (the organisation
     * holds it : never filed again) | 'not_received' (refiling allowed) | null (still uncertain). A late CCO is « received »,
     * a late BAN « not_received » for the purpose of refiling (it was refused) ; an operator's decision carries its proof.
     */
    public function establishedOutcome(): ?string
    {
        if (! $this->exists || ! \Illuminate\Support\Facades\Schema::hasTable('workforce_dsn_gateway_returns')) {
            return null;
        }
        $last = \App\Core\Workforce\Dsn\DsnGatewayReturn::query()->where('company_id', $this->company_id)->where('dsn_declaration_id', $this->id)
            // M-D.2 : a resolution whose proof was not declared clean by the antivirus establishes nothing (kept, never deleted)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('kind', 'resolution')->whereNotNull('proof_path')->whereNotNull('proof_scanned_at'))
                ->orWhere(fn ($q) => $q->where('late', true)->whereIn('kind', ['cco', 'ban'])))
            ->orderByDesc('id')->first();
        if (! $last) {
            return null;
        }

        return match (true) {
            $last->kind === 'cco', in_array($last->decision, ['received', 'accepted'], true) => 'received',
            default => 'not_received',
        };
    }

    /** M-D.2 — an uncertain transmission whose outcome is not established yet (a decision may still be recorded) */
    public function outcomeToEstablish(): bool
    {
        return in_array($this->gateway_status, ['poll_timeout', self::GATEWAY_TRANSMISSION_UNCERTAIN], true)
            && ! $this->isSuperseded() && ! $this->simulatedTimeout() && $this->establishedOutcome() === null;
    }

    /**
     * M-D.2 — a simulated declaration past the polling delay (before M-D.2 it could be timed out) : no organisation was asked,
     * nothing can have been accepted. An uncertainty REPORTED by a gateway is never waived this way.
     */
    private function simulatedTimeout(): bool
    {
        return $this->gateway_status === 'poll_timeout' && $this->wasSimulated();
    }

    /** M-D.2 — the organisation holds this declaration (established afterwards) : no other filing may replace it */
    public function establishedReceived(): bool
    {
        return in_array($this->gateway_status, ['poll_timeout', self::GATEWAY_TRANSMISSION_UNCERTAIN], true) && $this->establishedOutcome() === 'received';
    }

    /** M-D.1 — filed by a simulation (Null / file gateway), whatever the platform setting is today */
    public function wasSimulated(): bool
    {
        return in_array($this->gateway_driver, ['null', 'file'], true) || $this->gateway_environment === self::ENVIRONMENT_SIMULATION;
    }

    /**
     * M-D.1 — what a « submitted / accepted » status means for THIS row : simulation | sandbox | production | unknown (provenance
     * not demonstrable : never assumed real nor simulated) ; null before
     * any submission. Read from the row (driver, environment), never from the platform's current setting.
     */
    public function getTransmissionKindAttribute(): ?string
    {
        if (! array_key_exists('gateway_driver', $this->attributes)) {
            return null; // column not read
        }
        if ($this->attributes['gateway_driver'] === null) {
            // never submitted : nothing to say ; submitted before the driver was recorded : provenance not demonstrable
            return ($this->attributes['submitted_at'] ?? null) !== null || filled($this->attributes['submission_reference'] ?? null) ? 'unknown' : null;
        }
        if ($this->wasSimulated()) {
            return 'simulation';
        }
        if ($this->attributes['gateway_driver'] !== 'net-entreprises') {
            return 'unknown'; // another gateway : neither real nor simulated is assumed
        }

        return ($this->attributes['gateway_environment'] ?? null) === 'production' ? 'production' : 'sandbox';
    }

    /** ADR-981 — is any declaration of this run (current or replaced) of unknown outcome ? */
    public static function runHasUncertainOutcome(int $companyId, int $payrollRunId): bool
    {
        // M-D.2 : a declaration the organisation is established to hold blocks a new filing of the run just the same
        return self::withoutGlobalScopes()->where('company_id', $companyId)->where('payroll_run_id', $payrollRunId)->get()
            ->contains(fn (self $d) => $d->hasUncertainOutcome() || $d->establishedReceived());
    }

    /** ADR-981 — the operational declaration of each run (a replaced one stays readable by its id and in the history) */
    public function scopeCurrent($query)
    {
        return $query->whereNull('superseded_at');
    }

    // --- Scopes ---

    public function scopeDraft($query)
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    public function scopeValidated($query)
    {
        return $query->where('status', self::STATUS_VALIDATED);
    }

    public function scopeExported($query)
    {
        return $query->where('status', self::STATUS_EXPORTED);
    }

    public function scopeSubmitted($query)
    {
        return $query->where('status', self::STATUS_SUBMITTED);
    }

    public function scopeForPeriod($query, string $periodMonth)
    {
        return $query->where('period_month', $periodMonth);
    }
}
