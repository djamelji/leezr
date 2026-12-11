<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.83 (D5b2) — cancelling a pronounced (or notified) sanction, humans only, with a closed category and a written
 * explanation. Nothing is erased (decision, letters, proofs stay). The facts leave the sanction : invalidated when they
 * were not established or the contest was upheld, otherwise dismissed — NEVER eligible again (a new procedure on the same
 * facts is a legal appraisal, not automated). A cancelled sanction leaves the antecedents. The employee is told only when
 * the sanction had been notified to him ; an optional cancellation letter is communicable to him.
 */
final class DisciplineSanctionCancellation
{
    use StoresDisciplineDocuments;

    public function __construct(private DisciplineDecisionService $decisions) {}

    public function cancel(DisciplineSanction $sanction, Company $company, string $category, string $explanation, ?UploadedFile $letter, int $actorId, ?int $expected = null, ?int $preparedId = null): DisciplineSanction
    {
        if (! in_array($category, DisciplineSanction::CANCEL_CATEGORIES, true)) {
            throw ValidationException::withMessages(['category' => __('discipline.errors.cancel_category')]);
        }
        $stored = $letter ? $this->scan(['cancellation_letter' => $letter], (int) $company->id) : [];
        try {
            $s = DB::transaction(function () use ($sanction, $category, $explanation, $stored, $actorId, $expected, $preparedId) {
                $s = DisciplineSanction::query()->lockForUpdate()->findOrFail($sanction->id);
                if ($s->status === DisciplineSanction::STATUS_CANCELLED) {
                    throw new \DomainException(__('discipline.errors.already_cancelled'));
                }
                if ($expected !== null && $expected !== (int) $s->lock_version) {
                    throw new \DomainException(__('discipline.errors.case_stale'));
                }
                $c = DisciplineCase::query()->lockForUpdate()->findOrFail($s->case_id);
                $to = in_array($category, DisciplineSanction::CANCEL_INVALIDATES, true) ? DisciplineFact::STATE_INVALIDATED : DisciplineFact::STATE_DISMISSED;
                foreach (DisciplineFact::query()->where('sanction_id', $s->id)->lockForUpdate()->get() as $f) {
                    $from = $f->state;
                    $f->forceFill(['state' => $to, 'state_reason' => 'sanction_cancelled:'.$category, 'state_changed_at' => now(), 'state_changed_by' => $actorId,
                        'lock_version' => $f->lock_version + 1])->save(); // sanction_id kept : the history says which sanction they founded
                    DisciplineFactEvent::record($f, 'state_changed', $actorId, ['from' => $from, 'to' => $to, 'sanction_id' => $s->id, 'cancel_category' => $category]);
                }
                $this->attach($c, $stored, $actorId);
                if ($preparedId && $stored === []) {
                    DisciplineLetterService::useAs($c, $preparedId, 'cancellation', 'cancellation_letter', $actorId);
                }
                $s->forceFill(['status' => DisciplineSanction::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actorId, 'cancel_category' => $category,
                    'cancel_reason' => $explanation, 'lock_version' => $s->lock_version + 1])->save();
                $c->forceFill(['lock_version' => $c->lock_version + 1])->save();
                DisciplineCaseEvent::record($c, 'sanction_cancelled', $actorId, ['category' => $category, 'facts_to' => $to]);

                return $s;
            });
        } catch (\Throwable $e) {
            $this->forget($stored);

            throw $e;
        }
        if ($s->notified_on) {
            DB::afterCommit(fn () => $this->decisions->tellEmployee($company, DisciplineCase::query()->findOrFail($s->case_id), 'workforce.discipline_sanction_cancelled'));
        }

        return $s;
    }
}
