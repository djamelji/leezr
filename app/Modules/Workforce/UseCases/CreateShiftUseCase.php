<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\ScheduleTemplate;
use App\Core\Workforce\Shift;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Services\CompositionMaterializer;
use App\Modules\Workforce\Services\ShiftRuleValidator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CreateShiftUseCase
{
    public function execute(
        int $companyId,
        int $employeeId,
        string $date,
        string $startAt,
        string $endAt,
        string $timezone,
        ?int $scheduleTemplateId = null,
        ?int $workLocationId = null,
        ?string $notes = null,
        ?string $overstaffingAck = null,
        ?string $overstaffingReason = null,
        ?int $actorId = null,
        bool $skipOverstaffing = false,
        ?array $snapshotOverride = null,
        bool $materializeComposition = false,
        ?string $derogationReason = null,
        ?int $replacesShiftId = null,
    ): Shift {
        return DB::transaction(function () use (
            $companyId, $employeeId, $date, $startAt, $endAt, $timezone,
            $scheduleTemplateId, $workLocationId, $notes, $overstaffingAck, $overstaffingReason, $actorId, $skipOverstaffing, $snapshotOverride, $materializeComposition, $derogationReason, $replacesShiftId
        ) {
            $startAtCarbon = Carbon::parse($startAt);
            $endAtCarbon = Carbon::parse($endAt);

            // I6: Cohérence temporelle
            if ($endAtCarbon->lte($startAtCarbon)) {
                throw new \DomainException(__('workforce_errors.shift_end_at_must_be_after_start'));
            }

            // PAY-FIX-B10 — a shift is stored in WALL-CLOCK time of its zone. « UTC » is the application's fallback zone, not a
            // place : sent for a place that is not in UTC it silently shifted every hour of the shift (timesheet, presence).
            // Refused, with the place's zone ; an unknown zone is refused too. A real other zone (a site abroad) stays allowed.
            if (! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                throw new \DomainException(__('shift_rules.zone_unknown', ['sent' => $timezone]));
            }
            if (in_array($timezone, ['UTC', 'Etc/UTC'], true)) {
                try {
                    $placeZone = \App\Core\Workforce\ShiftTime::employeeZone($companyId, $employeeId);
                    $placeZone = $workLocationId ? \App\Core\Workforce\ShiftTime::placeZone($companyId, $workLocationId) : $placeZone;
                } catch (\DomainException) {
                    $placeZone = null; // no zone configured anywhere : nothing to compare with (said elsewhere)
                }
                if ($placeZone !== null && ! in_array($placeZone, ['UTC', 'Etc/UTC'], true)) {
                    throw new \DomainException(__('shift_rules.zone_mismatch', ['sent' => $timezone, 'expected' => $placeZone]));
                }
            }

            // I3: Employee actif
            $employee = Employee::withoutGlobalScopes()
                ->where('id', $employeeId)
                ->where('company_id', $companyId)
                ->first();

            if (! $employee || $employee->status !== Employee::STATUS_ACTIVE) {
                throw new \DomainException(__('workforce_errors.employee_must_be_active_to_be_assigned'));
            }
            // ADR-940 : said first (before coverage / overstaffing) — the Shift model guards every other path
            if ($employee->termination_date !== null && $date > $employee->termination_date->toDateString()) {
                throw new \DomainException(__('departures.shift_after_exit', ['date' => $employee->termination_date->isoFormat('L')]));
            }

            // I4: Contrat actif
            $contract = $employee->currentContract;
            if (! $contract || $contract->status !== EmploymentContract::STATUS_ACTIVE) {
                throw new \App\Modules\Workforce\Exceptions\ActiveContractRequired((int) $employee->id); // ADR-950.1
            }

            // I1: Pas de shift sur congé approved/consumed
            $hasLeave = LeaveRequest::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                ->where('date_from', '<=', $date)
                ->where('date_to', '>=', $date)
                ->exists();

            if ($hasLeave) {
                throw new \DomainException(__('workforce_errors.cannot_assign_shift_employee_has_approved_leave', ['p1' => $date]));
            }

            // I2: Pas de double booking (datetime overlap)
            $hasOverlap = Shift::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->overlapping($startAtCarbon, $endAtCarbon)
                ->exists();

            if ($hasOverlap) {
                throw new \DomainException(__('workforce_errors.cannot_assign_shift_employee_already_has_a'));
            }

            // I5: Cross-company checks
            $templateSnapshot = null;
            if ($scheduleTemplateId) {
                $template = ScheduleTemplate::withoutGlobalScopes()
                    ->where('id', $scheduleTemplateId)
                    ->where('company_id', $companyId)
                    ->first();

                if (! $template) {
                    throw new \DomainException(__('workforce_errors.schedule_template_does_not_belong_to_this'));
                }

                $templateSnapshot = $template->toSnapshot();
            }

            // ADR-721 — COPIE fidèle : on emporte le snapshot SOURCE (horaires/pauses/catégorie figés),
            // indépendamment d'un éventuel changement/suppression du modèle depuis la création d'origine.
            if ($snapshotOverride !== null) {
                $templateSnapshot = $snapshotOverride;
            }

            if ($workLocationId) {
                $locationExists = WorkLocation::withoutGlobalScopes()
                    ->where('id', $workLocationId)
                    ->where('company_id', $companyId)
                    ->exists();

                if (! $locationExists) {
                    throw new \DomainException(__('workforce_errors.work_location_does_not_belong_to_this'));
                }
            }

            // LOT F: effective work-time rules (daily rest, daily/weekly max, night work).
            $breakMinutes = (int) ($templateSnapshot['break_duration_minutes'] ?? 0);
            $ruleCheck = app(ShiftRuleValidator::class)->validate(
                companyId: $companyId,
                employeeId: $employeeId,
                contract: $contract,
                startAt: $startAtCarbon,
                endAt: $endAtCarbon,
                date: $date,
                breakMinutes: $breakMinutes,
                derogationReason: $derogationReason,
                timezone: $timezone ?? null, // C3.1 : the shift's own zone
            );

            // ADR-719 — contrôle de SUREFFECTIF (après le réglementaire, dans la transaction = pas de
            // fenêtre de concurrence). Peut lever OverstaffingConfirmationRequired si confirmation absente/périmée.
            // ADR-720 — ignoré dans une opération groupée : le lot évalue le sureffectif CUMULÉ en amont.
            $skipOverstaffing || app(\App\Modules\Workforce\Services\OverstaffingGuard::class)->enforce($companyId, [
                'employee_id' => $employeeId, 'date' => $date,
                'start_at' => $startAtCarbon->toDateTimeString(), 'end_at' => $endAtCarbon->toDateTimeString(),
                // C3.1 — a REPLACEMENT is evaluated against the holder's PLANNED contribution (his shift counted as present) :
                // replacing an absent holder on his own need is never « overstaffed » ; only what exceeds what the holder
                // would have provided is (was P1-3 : the holder ignored → a need already met by someone else alerted).
                'work_location_id' => $workLocationId, 'template_snapshot' => $templateSnapshot, 'replaces_shift_id' => $replacesShiftId,
            ], $overstaffingAck, $overstaffingReason, $actorId);

            $shift = Shift::create([
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'schedule_template_id' => $scheduleTemplateId,
                'work_location_id' => $workLocationId,
                'template_snapshot' => $templateSnapshot,
                'date' => $date,
                'start_at' => $startAtCarbon,
                'end_at' => $endAtCarbon,
                'timezone' => $timezone,
                'status' => Shift::STATUS_DRAFT,
                'metadata' => array_filter(['night_work' => $ruleCheck['night_work'],
                    // ADR-799 : constats de politique société et dérogation motivée, tracés sur le créneau.
                    'rule_warnings' => $ruleCheck['warnings'] ?: null, 'rule_derogation' => $ruleCheck['derogation']], fn ($v) => $v !== null),
            ]);
            if ($ruleCheck['derogation']) {
                app(\App\Core\Audit\AuditLogger::class)->logCompany($companyId, 'planning.rule_derogation', 'shift', (string) $shift->id,
                    ['actorId' => $actorId, 'metadata' => $ruleCheck['derogation']]);
            }

            if ($notes) {
                $shift->notes = $notes;
                $shift->save();
            }

            // M1 (ADR-724) — matérialisation des activités préconfigurées du modèle, DANS la transaction
            // (atomique : une activité invalide annule tout le shift). Jamais en copie (snapshotOverride =
            // CopyShiftsUseCase recopie les vraies ScheduledActivity) ni en duplication (sémantique préservée).
            if ($materializeComposition && $snapshotOverride === null) {
                app(CompositionMaterializer::class)->materializeFromSnapshot($companyId, $shift);
            }

            app(AuditLogger::class)->logCompany(
                companyId: $companyId,
                action: 'shift.created',
                targetType: 'shift',
                targetId: (string) $shift->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.planning',
                        'employee_id' => $employeeId,
                        'date' => $date,
                        'start_at' => $startAt,
                        'end_at' => $endAt,
                    ],
                ],
            );

            return $shift;
        });
    }
}
