<?php

namespace App\Modules\Workforce\Planning\Compliance;

use App\Core\Workforce\Shift;

/**
 * C2.2.1 (ADR-907) — SELECTIVE publication : which shifts of a selection can be published now, which stay drafts and why.
 *
 * The planning is evaluated AS IT WILL BE PUBLISHED (published shifts + the shifts kept ; the other drafts stay out), so
 * the dependencies between shifts are taken into account : two drafts that are each fine but together leave too little
 * rest are not both kept. Per employee, the shifts are taken in chronological order and a shift is kept only if the
 * resulting planning has no blocking finding touching it ; the final set is evaluated once more as a whole. Deterministic :
 * the same planning gives the same plan, and the publication recomputes it (no partial publication is ever silent).
 */
final class PublicationPlanner
{
    public function __construct(private PlanningComplianceEngine $engine) {}

    /**
     * @param  list<int>  $shiftIds
     * @return array{publish: list<int>, publish_items: list<array>, keep_draft: list<array>, report: array|null}
     */
    public function plan(int $companyId, array $shiftIds): array
    {
        $shifts = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $shiftIds)
            ->where('status', Shift::STATUS_DRAFT)->get()->sortBy(fn (Shift $s) => [$s->employee_id, $s->start_at?->getTimestamp()])->values();
        $keep = [];
        $kept = [];
        foreach ($shifts->groupBy('employee_id') as $employeeId => $mine) {
            $ids = $mine->pluck('id')->map(fn ($id) => (int) $id)->all();
            $whole = $this->evaluate($companyId, (int) $employeeId, $mine, $ids);
            if (! $this->blocks($whole)) {
                array_push($keep, ...$ids);

                continue;
            }
            $ok = [];
            foreach ($mine as $s) {
                $try = [...$ok, (int) $s->id];
                $report = $this->evaluate($companyId, (int) $employeeId, $mine, $try);
                if ($this->blocks($report)) {
                    $kept[] = $this->kept($s, $report);
                } else {
                    $ok = $try;
                }
            }
            array_push($keep, ...$ok);
        }

        $report = $keep === [] ? null : $this->engine->evaluate($companyId, $shifts->whereIn('id', $keep)->pluck('employee_id')->unique()->values()->all(),
            $shifts->whereIn('id', $keep)->min(fn ($s) => $s->date->toDateString()), $shifts->whereIn('id', $keep)->max(fn ($s) => $s->date->toDateString()),
            ['batch' => $keep, 'resulting' => true]);
        sort($keep);
        $names = collect($report['employees'] ?? [])->pluck('name', 'employee_id');
        $items = $shifts->whereIn('id', $keep)->sortBy(fn ($s) => $s->start_at?->getTimestamp())->map(fn (Shift $s) => [
            'shift_id' => (int) $s->id, 'employee_id' => (int) $s->employee_id, 'name' => $names[$s->employee_id] ?? null,
            'date' => $s->date->toDateString(), 'start_at' => $s->start_at?->format('H:i'), 'end_at' => $s->end_at?->format('H:i'),
        ])->values()->all();

        return ['publish' => $keep, 'publish_items' => $items, 'keep_draft' => $kept, 'report' => $report];
    }

    private function evaluate(int $companyId, int $employeeId, $mine, array $batch): array
    {
        return $this->engine->evaluate($companyId, [$employeeId], $mine->min(fn ($s) => $s->date->toDateString()), $mine->max(fn ($s) => $s->date->toDateString()),
            ['batch' => $batch, 'resulting' => true]);
    }

    private function blocks(array $report): bool
    {
        return $report['blocking'];
    }

    /** A shift that stays a draft : the blocking findings that involve it, in the user's language. */
    private function kept(Shift $s, array $report): array
    {
        $findings = collect($report['employees'][0]['findings'] ?? [])
            ->filter(fn ($f) => $f['in_batch'] && $f['severity'] === PlanningComplianceEngine::BLOCKING && in_array((int) $s->id, $f['shift_ids'], true));
        if ($findings->isEmpty()) {
            $findings = collect($report['employees'][0]['findings'] ?? [])->filter(fn ($f) => $f['in_batch'] && $f['severity'] === PlanningComplianceEngine::BLOCKING);
        }

        return [
            'shift_id' => (int) $s->id, 'employee_id' => (int) $s->employee_id, 'name' => $report['employees'][0]['name'] ?? null,
            'date' => $s->date->toDateString(), 'start_at' => $s->start_at?->format('H:i'), 'end_at' => $s->end_at?->format('H:i'),
            'reasons' => $findings->map(fn ($f) => ['check' => $f['check'], 'message' => $f['message'], 'action' => $f['action']])->values()->all(),
        ];
    }
}
