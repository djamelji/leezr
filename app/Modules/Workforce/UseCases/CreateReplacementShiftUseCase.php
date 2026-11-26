<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Shift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Remplacement guidé (Smart Planning Lot 3 complément, ADR-717).
 *
 * Crée un NOUVEAU shift pour le remplaçant en RÉUTILISANT les UseCases existants :
 *  - CreateShiftUseCase → re-valide tous les invariants (salarié actif, contrat actif, pas de congé,
 *    pas de double-booking, cohérence horaire, cross-company) pour le remplaçant ;
 *  - PublishShiftsUseCase → publication atomique (verrou + re-validation au publish).
 *
 * Invariants respectés :
 *  - Le Shift initial publié n'est NI supprimé NI réaffecté (préservé tel quel).
 *  - Lien d'audit via replaces_shift_id (initiale ↔ remplacement).
 *  - Fenêtre partielle : on remplace uniquement [startAt,endAt] (créneau non assuré).
 *  - Pas de double-comptage : l'absent est exclu de la couverture sur sa fenêtre (ADR-717) ; le
 *    remplaçant, réellement affecté, compte une seule fois.
 */
class CreateReplacementShiftUseCase
{
    public function execute(
        int $companyId,
        int $originalShiftId,
        int $replacementEmployeeId,
        string $startAt,
        string $endAt,
        ?int $reviewerId = null,
        ?string $overstaffingAck = null,
        ?string $overstaffingReason = null,
        bool $acknowledgeUnverifiable = false, // C2.2.1 — explicit acknowledgement of critical checks not verifiable
        ?string $complianceReason = null,
    ): Shift {
        $original = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)->findOrFail($originalShiftId);

        // Le remplacement ne s'applique qu'à une affectation PUBLIÉE (un brouillon se modifie directement).
        if ($original->status !== Shift::STATUS_PUBLISHED) {
            throw new \DomainException(__('workforce_errors.only_a_published_shift_can_be_replaced'));
        }

        $start = Carbon::parse($startAt);
        $end = Carbon::parse($endAt);

        // La fenêtre de remplacement doit tenir dans le shift initial (on ne remplace pas au-delà).
        if ($start->lt($original->start_at) || $end->gt($original->end_at)) {
            throw new \DomainException(__('workforce_errors.replacement_window_must_fall_within_the_original'));
        }
        if ($replacementEmployeeId === (int) $original->employee_id) {
            throw new \DomainException(__('workforce_errors.replacement_must_be_a_different_employee_than'));
        }

        return DB::transaction(function () use (
            $companyId, $original, $replacementEmployeeId, $start, $end, $reviewerId, $overstaffingAck, $overstaffingReason, $acknowledgeUnverifiable, $complianceReason
        ) {
            // 1) Brouillon pour le remplaçant (hérite modèle/lieu → même catégorie de couverture).
            $draft = app(CreateShiftUseCase::class)->execute(
                companyId: $companyId,
                employeeId: $replacementEmployeeId,
                date: $original->date->toDateString(),
                startAt: $start->toDateTimeString(),
                endAt: $end->toDateTimeString(),
                timezone: $original->timezone,
                scheduleTemplateId: $original->schedule_template_id,
                workLocationId: $original->work_location_id,
                notes: null,
                overstaffingAck: $overstaffingAck,
                overstaffingReason: $overstaffingReason,
                actorId: $reviewerId,
                replacesShiftId: $original->id,
            );

            // 2) Lien d'audit vers l'affectation initiale.
            $draft->replaces_shift_id = $original->id;
            $draft->save();

            // 3) Publication atomique (re-valide au publish).
            app(PublishShiftsUseCase::class)->execute($companyId, [$draft->id], $complianceReason, $reviewerId, $acknowledgeUnverifiable);

            app(AuditLogger::class)->logCompany(
                companyId: $companyId,
                action: 'shift.replacement_created',
                targetType: 'shift',
                targetId: (string) $draft->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.planning',
                        'original_shift_id' => $original->id,
                        'original_employee_id' => $original->employee_id,
                        'replacement_employee_id' => $replacementEmployeeId,
                        'window_start' => $start->toDateTimeString(),
                        'window_end' => $end->toDateTimeString(),
                        'reviewer_id' => $reviewerId,
                    ],
                ],
            );

            return $draft->fresh();
        });
    }
}
