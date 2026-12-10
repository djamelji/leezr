<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.81 (D5a) — disciplinary cases, preparation only. Opening reserves the chosen facts atomically ; the simplified
 * path is admitted only for a planned measure whose validated catalogue entry does not require an interview ; the
 * interview path records a dated convocation (the act engaging the proceedings) then the interview held with its
 * report. Exits : abandoned before any engagement (facts released) or closed without sanction (facts dismissed). Never
 * pronounces, never recreates a case on its own. Nothing on pay, time or contract.
 */
final class DisciplineCaseService
{
    public function __construct(private DisciplineFactRegistry $registry) {}

    /**
     * @param  list<int>  $factIds
     */
    public function open(Company $company, int $employeeId, array $factIds, string $path, ?string $planned, string $summary, int $actorId): DisciplineCase
    {
        $factIds = array_values(array_unique(array_map('intval', $factIds)));
        $facts = DisciplineFact::query()->where('company_id', $company->id)->whereIn('id', $factIds)->get();
        if ($factIds === [] || $facts->count() !== count($factIds) || $facts->contains(fn ($f) => (int) $f->employee_id !== $employeeId)) {
            throw ValidationException::withMessages(['fact_ids' => __('discipline.errors.facts_invalid')]);
        }
        foreach ($facts as $f) {
            if ($why = DisciplineFactRegistry::openingRefusal($f, $company->market_key)) {
                throw ValidationException::withMessages(['fact_ids' => __('discipline.errors.fact_'.$why, ['what' => \App\Modules\Workforce\Discipline\Http\WorkIncidentController::natureLabel($f->nature)])]);
            }
        }
        $this->checkPath($company, $path, $planned);

        return DB::transaction(function () use ($company, $employeeId, $factIds, $path, $planned, $summary, $actorId) {
            $case = DisciplineCase::create(['company_id' => $company->id, 'employee_id' => $employeeId, 'status' => DisciplineCase::STATUS_DRAFT, 'path' => $path,
                'planned_sanction' => $planned, 'summary' => trim($summary), 'opened_by' => $actorId, 'lock_version' => 0]);
            $this->registry->reserve($factIds, (int) $case->id, $actorId); // atomic : a concurrent case → DomainException, rolled back
            DisciplineCaseEvent::record($case, 'opened', $actorId, ['facts' => $factIds, 'path' => $path, 'planned_sanction' => $planned]);

            return $case;
        });
    }

    public function convoke(DisciplineCase $case, string $sentOn, string $mode, string $interviewOn, int $actorId, ?int $expected = null, ?int $preparedId = null): DisciplineCase
    {
        $c = $this->mutate($case, $expected, function (DisciplineCase $c) use ($sentOn, $mode, $interviewOn, $actorId, $preparedId) {
            if ($c->path !== 'interview') {
                throw new \DomainException(__('discipline.errors.not_interview_path'));
            }
            if ($interviewOn < $sentOn) {
                throw ValidationException::withMessages(['interview_on' => __('discipline.errors.interview_before_convocation')]);
            }
            if ($preparedId) { // ADR-962.83 : the prepared convocation becomes the sent one — for the SAME interview date
                $p = DisciplineLetterService::usable($c, 'convocation');
                $said = $p ? (\App\Core\Documents\GeneratedDocument::withoutGlobalScopes()->where('company_id', $c->company_id)->where('id', $p->generated_document_id)->value('generation_snapshot') ?? []) : [];
                $said = is_string($said) ? (array) json_decode($said, true) : (array) $said;
                if (($said['discipline.interview_date_formatted'] ?? null) !== \Carbon\CarbonImmutable::parse($interviewOn)->locale('fr')->translatedFormat('j F Y')) {
                    throw ValidationException::withMessages(['interview_on' => __('discipline.errors.letter_interview_mismatch')]);
                }
                DisciplineLetterService::useAs($c, $preparedId, 'convocation', 'convocation_letter', $actorId);
            }
            $c->forceFill(['convocation_sent_on' => $sentOn, 'convocation_mode' => $mode, 'interview_on' => $interviewOn])->save();
            DisciplineCaseEvent::record($c, 'convoked', $actorId, ['sent_on' => $sentOn, 'mode' => $mode, 'interview_on' => $interviewOn]);
        });
        // ADR-962.82 — once recorded, the employee sees his convocation in his space (in-app, content-free : never a legal notification)
        DB::afterCommit(fn () => app(DisciplineDecisionService::class)->tellEmployee(\App\Core\Models\Company::findOrFail($c->company_id), $c, 'workforce.discipline_convocation'));

        return $c;
    }

    public function recordInterview(DisciplineCase $case, string $heldOn, string $report, int $actorId, ?int $expected = null): DisciplineCase
    {
        return $this->mutate($case, $expected, function (DisciplineCase $c) use ($heldOn, $report, $actorId) {
            if (! $c->engaged()) {
                throw new \DomainException(__('discipline.errors.no_convocation'));
            }
            if ($heldOn < $c->convocation_sent_on->toDateString()) {
                throw ValidationException::withMessages(['held_on' => __('discipline.errors.interview_before_convocation')]);
            }
            $c->forceFill(['interview_held_on' => $heldOn, 'interview_report' => trim($report)])->save();
            DisciplineCaseEvent::record($c, 'interview_held', $actorId, ['held_on' => $heldOn]);
        });
    }

    /** Abandoned BEFORE any engagement : the facts are released (eligible again), never re-opened on their own. */
    public function abandon(DisciplineCase $case, string $reason, int $actorId, ?int $expected = null): DisciplineCase
    {
        return $this->close($case, $reason, $actorId, $expected, DisciplineCase::STATUS_ABANDONED, DisciplineFact::STATE_ELIGIBLE);
    }

    /** Examined and closed without sanction : the facts are dismissed (never founding a new trigger). */
    public function closeWithoutSanction(DisciplineCase $case, string $reason, int $actorId, ?int $expected = null): DisciplineCase
    {
        return $this->close($case, $reason, $actorId, $expected, DisciplineCase::STATUS_CLOSED, DisciplineFact::STATE_DISMISSED);
    }

    private function close(DisciplineCase $case, string $reason, int $actorId, ?int $expected, string $status, string $factState): DisciplineCase
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return $this->mutate($case, $expected, function (DisciplineCase $c) use ($reason, $actorId, $status, $factState) {
            if ($status === DisciplineCase::STATUS_ABANDONED && $c->engaged()) {
                throw new \DomainException(__('discipline.errors.engaged_cannot_abandon'));
            }
            $c->forceFill(['status' => $status, 'closed_at' => now(), 'closed_by' => $actorId, 'close_reason' => trim($reason)])->save();
            $this->registry->leaveCase((int) $c->id, $factState, $status === DisciplineCase::STATUS_ABANDONED ? 'case_abandoned' : 'case_closed_without_sanction', $actorId);
            DisciplineCaseEvent::record($c, $status, $actorId, ['reason' => trim($reason)]);
        });
    }

    private function checkPath(Company $company, string $path, ?string $planned): void
    {
        if (! in_array($path, DisciplineCase::PATHS, true)) {
            throw ValidationException::withMessages(['path' => __('discipline.errors.path_required')]);
        }
        if ($planned === null) {
            if ($path === 'simplified') { // the simplified path exists only for a measure that admits it
                throw ValidationException::withMessages(['planned_sanction' => __('discipline.errors.simplified_needs_sanction')]);
            }

            return;
        }
        $entry = collect(DisciplineSanctions::scale($company))->firstWhere('code', $planned);
        if (! $entry) {
            throw ValidationException::withMessages(['planned_sanction' => __('discipline.errors.sanction_not_in_scale')]);
        }
        if ($path === 'simplified' && $entry['interview'] !== 'optional') {
            throw ValidationException::withMessages(['path' => __('discipline.errors.interview_required')]);
        }
    }

    private function mutate(DisciplineCase $case, ?int $expected, callable $fn): DisciplineCase
    {
        return DB::transaction(function () use ($case, $expected, $fn) {
            $c = DisciplineCase::query()->lockForUpdate()->findOrFail($case->id);
            if (! in_array($c->status, DisciplineCase::OPEN, true)) {
                throw new \DomainException(__('discipline.errors.case_closed'));
            }
            if ($expected !== null && $expected !== (int) $c->lock_version) {
                throw new \DomainException(__('discipline.errors.case_stale'));
            }
            $fn($c);
            $c->forceFill(['lock_version' => $c->lock_version + 1])->save();

            return $c;
        });
    }
}
