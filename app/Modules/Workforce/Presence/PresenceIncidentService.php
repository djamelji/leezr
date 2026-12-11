<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Requests\RequestDecisionNotifier;
use App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase;
use App\Modules\Workforce\UseCases\RecordManualTimeEntryUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use App\Modules\Workforce\UseCases\UpdateTimeEntryUseCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-904 (P0 présence C) — the HUMAN steps of an incident, always traced (event with author, reason) :
 *
 *  - requestJustification (manager) : detected → awaiting_justification, the employee is told ;
 *  - justify (employee, own incident only) : → awaiting_decision ; he explains, may propose the real times of a
 *    forgotten punch or name the absence type — he never changes a punch himself ;
 *  - decide (manager with time_manage, inside his perimeter) : → confirmed with a qualification and a reason. A
 *    « forgotten punch » records / closes the punch through the existing use cases (reason kept) ; a « justified
 *    absence » records an approved absence of a type WITHOUT counter (a counter-consuming type goes through a leave
 *    request) ; an « unjustified absence » is a qualification only : no pay consequence is derived here.
 * The decision is written BEFORE its side effects, so the re-evaluation they trigger never overrides it.
 */
final class PresenceIncidentService
{
    public function requestJustification(PresenceIncident $i, User $actor, ?string $message): PresenceIncident
    {
        return DB::transaction(function () use ($i, $actor, $message) {
            $i = $this->locked($i);
            $this->assertOpen($i);
            $from = $i->status;
            $i->status = PresenceIncident::STATUS_AWAITING_JUSTIFICATION;
            $i->responsible_user_id = $actor->id;
            $i->lock_version++;
            $i->save();
            PresenceIncidentEvent::record($i, 'justification_requested', 'manager', $actor->id, ['message' => $message], $from);
            DB::afterCommit(fn () => $this->tellEmployee($i, 'workforce.presence_reminder'));

            return $i;
        });
    }

    /** @param  array{kind: string, text: string, clock_in?: ?string, clock_out?: ?string, leave_type_id?: ?int}  $data  clock times = wall clock of the workplace */
    public function justify(PresenceIncident $i, User $employeeUser, array $data): PresenceIncident
    {
        $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->find($i->employee_id);
        if (! $employee || (int) $employee->user_id !== (int) $employeeUser->id) {
            throw new \DomainException(__('presence.errors.not_yours'));
        }
        if (trim((string) ($data['text'] ?? '')) === '') {
            throw ValidationException::withMessages(['text' => __('presence.errors.justification_required')]);
        }
        if ($data['kind'] === 'forgotten_punch' && (empty($data['clock_in']) || (empty($data['clock_out']) && $i->type !== 'late_arrival'))) {
            throw ValidationException::withMessages(['clock_in' => __('presence.errors.proposed_times_required')]);
        }

        // ADR-962.76 (D2) — an optional supporting document, scanned BEFORE the transaction (nothing kept if refused)
        $document = null;
        if (($data['document'] ?? null) instanceof \Illuminate\Http\UploadedFile) {
            if (! \App\Modules\Workforce\Absences\AbsenceJustificationService::available()) { // no antivirus : refused, said
                throw ValidationException::withMessages(['document' => __('absences.justification_unavailable')]);
            }
            try {
                $document = app(\App\Modules\Workforce\Documents\QuarantinedUpload::class)->store($data['document'], 'presence/'.$i->company_id.'/'.$i->id, (int) $i->company_id, \App\Core\Storage\StoragePurpose::Optional, 'presence') // ADR-963 : an OPTIONAL supporting piece → blockable
                    + ['by' => $employeeUser->id, 'at' => now()->toIso8601String()];
            } catch (\App\Modules\Workforce\Documents\QuarantineRefused $e) {
                throw ValidationException::withMessages(['document' => __($e->reason === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed')]);
            }
        }

        try {
            return $this->recordJustification($i, $employeeUser, $data, $document);
        } catch (\Throwable $e) {
            if ($document) { // a failed recording never leaves an orphan file behind
                app(\App\Core\Storage\TenantStorage::class)->release('local', $document['path']);
            }
            throw $e;
        }
    }

    private function recordJustification(PresenceIncident $i, User $employeeUser, array $data, ?array $document): PresenceIncident
    {
        return DB::transaction(function () use ($i, $employeeUser, $data, $document) {
            $i = $this->locked($i);
            $this->assertOpen($i);
            $from = $i->status;
            if ($document) {
                if (! empty($i->justification_document['path'])) { // the replaced file is removed once the new one is recorded
                    $old = $i->justification_document['path'];
                    DB::afterCommit(fn () => app(\App\Core\Storage\TenantStorage::class)->release('local', $old));
                }
                $i->justification_document = $document;
            }
            $zone = $i->timezone ?: ShiftTime::companyZone($i->company_id);
            $i->forceFill([
                'status' => PresenceIncident::STATUS_AWAITING_DECISION, 'justification_kind' => $data['kind'], 'justification' => trim($data['text']),
                'proposed_clock_in' => ! empty($data['clock_in']) ? ShiftTime::instant($data['clock_in'], $zone) : null,
                'proposed_clock_out' => ! empty($data['clock_out']) ? ShiftTime::instant($data['clock_out'], $zone) : null,
                'justified_by_user_id' => $employeeUser->id, 'justified_at' => now(), 'lock_version' => $i->lock_version + 1,
            ])->save();
            PresenceIncidentEvent::record($i, 'justified', 'employee', $employeeUser->id, ['kind' => $data['kind'], 'leave_type_id' => $data['leave_type_id'] ?? null, 'document' => $document !== null], $from);
            DB::afterCommit(fn () => $this->tellManagers($i));

            return $i;
        });
    }

    /**
     * @param  array{qualification: string, reason: string, leave_type_id?: ?int, clock_in?: ?string, clock_out?: ?string, expected_version?: ?int}  $data
     *         clock times = wall clock of the workplace (or ISO instants)
     */
    public function decide(PresenceIncident $i, User $actor, array $data): PresenceIncident
    {
        $q = (string) ($data['qualification'] ?? '');
        if (! in_array($q, PresenceIncident::QUALIFICATIONS[$i->type] ?? [], true)) {
            throw ValidationException::withMessages(['qualification' => __('presence.errors.bad_qualification')]);
        }
        if (trim((string) ($data['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => __('presence.errors.reason_required')]);
        }

        return DB::transaction(function () use ($i, $actor, $data, $q) {
            $i = $this->locked($i);
            if (isset($data['expected_version']) && $data['expected_version'] !== null && (int) $data['expected_version'] !== (int) $i->lock_version) {
                throw new \DomainException(__('presence.errors.stale'));
            }
            $this->assertOpen($i);
            $from = $i->status;
            $i->forceFill(['status' => PresenceIncident::STATUS_CONFIRMED, 'qualification' => $q, 'decision_reason' => trim($data['reason']),
                'decided_by_user_id' => $actor->id, 'decided_at' => now(), 'resolved_at' => now(), 'lock_version' => $i->lock_version + 1])->save();
            $effects = $this->effects($i, $actor, $q, $data);
            PresenceIncidentEvent::record($i, 'decided', 'manager', $actor->id, ['qualification' => $q, 'reason' => trim($data['reason'])] + $effects, $from);
            app(\App\Modules\Workforce\Discipline\DisciplineFactRegistry::class)->fromPresenceIncident($i, $actor->id); // ADR-962.79 — unjustified → a fact of the registry
            $approved = ! in_array($q, ['unjustified_absence', 'unjustified'], true);
            RequestDecisionNotifier::afterCommit((int) $i->company_id, (int) $i->employee_id, 'presence', $approved, trim($data['reason']),
                ['date' => $i->local_date?->toDateString(), 'what' => __('presence.type.'.$i->type), 'decision' => __('presence.qualification.'.$q)], "presence:{$i->id}");

            return $i;
        });
    }

    /** Side effects of a decision through the EXISTING use cases (same guards : overlap, locked timesheet, balance). */
    private function effects(PresenceIncident $i, User $actor, string $q, array $data): array
    {
        $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->findOrFail($i->employee_id);
        $zone = $i->timezone ?: ShiftTime::companyZone($i->company_id);
        $at = fn (?string $v) => $v ? (preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $v) ? \Carbon\CarbonImmutable::parse($v)->utc() : ShiftTime::instant($v, $zone)) : null;

        if ($q === 'forgotten_punch') {
            $in = $at($data['clock_in'] ?? null) ?? ($i->proposed_clock_in ? \Carbon\CarbonImmutable::instance($i->proposed_clock_in) : null);
            $out = $at($data['clock_out'] ?? null) ?? ($i->proposed_clock_out ? \Carbon\CarbonImmutable::instance($i->proposed_clock_out) : null);
            $open = $i->time_entry_id ? TimeEntry::withoutGlobalScopes()->where('company_id', $i->company_id)->whereNull('clock_out')->find($i->time_entry_id) : null;
            if ($open && $out) {
                app(UpdateTimeEntryUseCase::class)->execute($open, ['clock_out' => $out->toIso8601String(), 'reason' => trim($data['reason'])], $actor->id);

                return ['time_entry_id' => $open->id, 'action' => 'closed'];
            }
            if (! $in || ! $out) {
                throw ValidationException::withMessages(['clock_in' => __('presence.errors.punch_required')]);
            }
            $entry = app(RecordManualTimeEntryUseCase::class)->execute((int) $i->company_id, $employee, $i->local_date->toDateString(), $in->toIso8601String(), $out->toIso8601String());
            $entry->forceFill(['metadata' => array_merge((array) $entry->metadata, ['presence_incident_id' => $i->id, 'reason' => trim($data['reason']), 'recorded_by' => $actor->id])])->save();
            $i->forceFill(['time_entry_id' => $entry->id])->save();

            return ['time_entry_id' => $entry->id, 'action' => 'recorded'];
        }

        // C3 (ADR-907) — the exact missing window becomes a typed absence (leave engine with hours)
        if ($q === 'partial_absence') {
            if (empty($data['leave_type_id'])) {
                throw ValidationException::withMessages(['leave_type_id' => __('presence.errors.leave_type_required')]);
            }
            $leave = app(\App\Modules\Workforce\WorkDay\WorkDayService::class)->absenceForIncident($actor, $employee, (int) $i->id, $i->local_date->toDateString(),
                (int) $data['leave_type_id'], trim($data['reason']));
            $i->forceFill(['leave_request_id' => $leave->id])->save();

            return ['leave_request_id' => $leave->id, 'from' => substr((string) $leave->start_time, 0, 5), 'to' => substr((string) $leave->end_time, 0, 5)];
        }

        // C3 — worked during an approved absence : one of the two facts is kept, never both (I8)
        if ($i->type === 'leave_presence_conflict' && $i->leave_request_id && in_array($q, ['presence_confirmed', 'leave_confirmed'], true)) {
            $leave = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $i->company_id)->findOrFail($i->leave_request_id);
            if ($q === 'presence_confirmed') {
                if ($leave->date_from->toDateString() !== $leave->date_to->toDateString()) {
                    throw ValidationException::withMessages(['qualification' => __('workday.errors.multi_day_leave')]);
                }
                app(\App\Modules\Workforce\UseCases\CancelLeaveRequestUseCase::class)->execute($leave, trim($data['reason']));

                return ['leave_request_id' => $leave->id, 'action' => 'leave_cancelled'];
            }
            $window = $leave->absentWindowOn(\Illuminate\Support\Carbon::parse($i->local_date->toDateString()));
            $zone = $i->timezone ?: ShiftTime::employeeZone((int) $i->company_id, (int) $i->employee_id);
            $ls = ShiftTime::instant($window[0]->format('Y-m-d H:i:s'), $zone);
            $le = ShiftTime::instant($window[1]->format('Y-m-d H:i:s'), $zone);
            $removed = [];
            foreach (TimeEntry::withoutGlobalScopes()->where('company_id', $i->company_id)->where('employee_id', $i->employee_id)->whereDate('date', $i->local_date)->get() as $e) {
                if ($e->clock_in && $e->clock_out && $e->clock_in->lt($le) && $e->clock_out->gt($ls)) {
                    $removed[] = ['id' => $e->id, 'clock_in' => $e->clock_in->toIso8601String(), 'clock_out' => $e->clock_out->toIso8601String()];
                    app(\App\Modules\Workforce\UseCases\DeleteTimeEntryUseCase::class)->execute($e);
                }
            }

            return ['leave_request_id' => $leave->id, 'action' => 'punches_removed', 'removed_punches' => $removed]; // trace kept in the event
        }

        if ($q === 'justified_absence' && ! empty($data['leave_type_id'])) {
            $type = LeaveType::withoutCompanyScope()->where('company_id', $i->company_id)->find((int) $data['leave_type_id']);
            if (! $type) {
                throw ValidationException::withMessages(['leave_type_id' => __('presence.errors.leave_type_required')]);
            }
            if ($type->consumesBalance()) {
                throw ValidationException::withMessages(['leave_type_id' => __('presence.errors.leave_type_consumes')]);
            }
            $d = $i->local_date->toDateString();
            $leave = app(RequestLeaveUseCase::class)->execute(employee: $employee, leaveTypeId: $type->id, dateFrom: $d, dateTo: $d, daysCountHundredths: 100,
                reason: trim($data['reason']));
            app(ApproveLeaveRequestUseCase::class)->execute(request: $leave->fresh(), reviewerId: $actor->id, reviewNote: __('presence.type.'.$i->type));
            $i->forceFill(['leave_request_id' => $leave->id])->save();

            return ['leave_request_id' => $leave->id, 'leave_type' => $type->code];
        }

        return [];
    }

    private function locked(PresenceIncident $i): PresenceIncident
    {
        return PresenceIncident::withoutGlobalScopes()->where('company_id', $i->company_id)->lockForUpdate()->findOrFail($i->id);
    }

    private function assertOpen(PresenceIncident $i): void
    {
        if (! $i->isOpen()) {
            throw new \DomainException(__('presence.errors.not_open'));
        }
    }

    private function tellEmployee(PresenceIncident $i, string $topic): void
    {
        try {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->find($i->employee_id);
            $user = $employee?->user_id ? User::find($employee->user_id) : null;
            $company = Company::find($i->company_id);
            if ($user && $company) {
                NotificationDispatcher::send($topic, collect([$user]), ['name' => trim($employee->first_name.' '.$employee->last_name), 'what' => __('presence.type.'.$i->type, [], $user->locale ?: 'fr'),
                    'date' => $i->local_date?->locale($user->locale ?: 'fr')->isoFormat('D MMM YYYY'), 'start' => $i->expected_start?->format('H:i') ?? '', 'minutes' => (string) ($i->minutes ?? ''),
                    'link' => '/company/workforce/me'], $company, null, "presence:{$i->id}:justification_requested");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function tellManagers(PresenceIncident $i): void
    {
        try {
            $company = Company::find($i->company_id);
            $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->find($i->employee_id);
            if (! $company || ! $employee) {
                return;
            }
            $notifier = app(PresenceNotifier::class);
            $to = $notifier->managers($company, $employee);
            foreach ($to as $user) {
                NotificationDispatcher::send('workforce.presence_justified', collect([$user]), ['name' => trim($employee->first_name.' '.$employee->last_name),
                    'what' => __('presence.type.'.$i->type, [], $user->locale ?: 'fr'), 'date' => $i->local_date?->locale($user->locale ?: 'fr')->isoFormat('D MMM YYYY'),
                    'start' => $i->expected_start?->format('H:i') ?? '', 'minutes' => '', 'link' => '/company/workforce/requests'], $company, null, "presence:{$i->id}:justified:{$user->id}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
