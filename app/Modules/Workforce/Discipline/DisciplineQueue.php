<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use Carbon\CarbonImmutable;

/**
 * ADR-962.83 (D5b2) — the « to handle » queue : operational alerts, each leading to its case (or to the employee's
 * registry for a fact not yet in a case). Distinct from the regulatory checks, it never changes a legal delay :
 *  - blocked     : a draft case that can no longer be pronounced, or whose indispensable check is unavailable (said as such,
 *                  never as « close to its deadline ») ;
 *  - deadline    : the latest pronouncement date within the next THRESHOLD_DAYS days ;
 *  - prescription: an eligible or reserved fact whose prescription ends within THRESHOLD_DAYS days ;
 *  - contest     : a contestation open on a fact ;
 *  - requalified : a fact held by an open case, or founding a live sanction, invalidated by its source ;
 *  - receipt     : a registered letter without a recorded receipt RECEIPT_DAYS days after sending (a reminder, not a
 *                  legal delay ; never for a hand delivery, signed on the spot).
 * Thresholds are defaults, not settings, in this MVP.
 */
final class DisciplineQueue
{
    public const THRESHOLD_DAYS = 5;

    public const RECEIPT_DAYS = 15;

    public const RECEIPT_TRACKED = ['registered_mail'];

    /** The blockings that mean « cannot be pronounced as things stand », as opposed to a step still to do. */
    private const HARD = ['time_barred', 'too_late', 'catalog_unavailable', 'prescription_unavailable', 'delays_unavailable', 'calendar_unavailable'];

    public function __construct(private DisciplineDecisionService $decisions) {}

    /** @return list<array<string, mixed>> most urgent first */
    public function for(Company $company, string $today, ?int $exceptEmployeeId = null): array
    {
        $limit = CarbonImmutable::parse($today)->addDays(self::THRESHOLD_DAYS)->toDateString();
        $items = [];
        $cases = DisciplineCase::query()->where('company_id', $company->id)->where('status', DisciplineCase::STATUS_DRAFT)
            ->when($exceptEmployeeId, fn ($q) => $q->where('employee_id', '!=', $exceptEmployeeId))->limit(300)->get();
        $names = $this->names($company->id);
        foreach ($cases as $c) {
            $r = $this->decisions->readiness($c, $company, $today);
            $hard = array_values(array_intersect($r['blocking'], self::HARD));
            if ($hard) {
                $items[] = $this->item('blocked', $c->id, (int) $c->employee_id, $names, null, array_map(fn ($b) => __('discipline.blocking.'.$b), $hard));
            } elseif ($c->decision_sanction && ($latest = $r['regulatory']['latest'] ?? null) && $latest <= $limit) {
                $items[] = $this->item('deadline', $c->id, (int) $c->employee_id, $names, $latest);
            }
        }
        $facts = DisciplineFact::query()->where('company_id', $company->id)
            ->when($exceptEmployeeId, fn ($q) => $q->where('employee_id', '!=', $exceptEmployeeId))->where(fn ($q) => $q
                ->whereIn('state', [DisciplineFact::STATE_ELIGIBLE, DisciplineFact::STATE_RESERVED, DisciplineFact::STATE_SANCTIONED])
                ->orWhere('contest_status', 'open')
                ->orWhere(fn ($q) => $q->where('state', DisciplineFact::STATE_INVALIDATED)->whereIn('state_reason', ['source_requalified', 'source_fact_vanished', 'source_cancelled'])
                    ->where(fn ($q) => $q->whereNotNull('procedure_id')->orWhereNotNull('sanction_id'))))
            ->limit(500)->get();
        $market = $company->market_key;
        $openCases = DisciplineCase::query()->where('company_id', $company->id)->whereIn('status', DisciplineCase::OPEN)->pluck('id')->all();
        $liveSanctions = DisciplineSanction::query()->where('company_id', $company->id)->where('status', '!=', DisciplineSanction::STATUS_CANCELLED)->pluck('id')->all();
        foreach ($facts as $f) {
            $label = __('discipline.queue.fact', ['nature' => \App\Modules\Workforce\Discipline\Http\WorkIncidentController::natureLabel($f->nature), 'date' => $f->occurred_on->translatedFormat('j M Y')]);
            if ($f->contest_status === 'open') {
                $items[] = $this->item('contest', $f->procedure_id, (int) $f->employee_id, $names, null, [$label]);
            }
            if ($f->state === DisciplineFact::STATE_INVALIDATED) {
                if (in_array($f->procedure_id, $openCases, true) || in_array($f->sanction_id, $liveSanctions, true)) {
                    $items[] = $this->item('requalified', $f->procedure_id, (int) $f->employee_id, $names, null, [$label]);
                }

                continue;
            }
            // a reserved or sanctioned fact whose source was cancelled / requalified : never changed silently, said here
            if (in_array($f->state, [DisciplineFact::STATE_RESERVED, DisciplineFact::STATE_SANCTIONED], true) && ! DisciplineFactRegistry::sourceValid($f)
                && (in_array($f->procedure_id, $openCases, true) || in_array($f->sanction_id, $liveSanctions, true))) {
                $items[] = $this->item('requalified', $f->procedure_id, (int) $f->employee_id, $names, null, [$label]);

                continue;
            }
            if ($f->state === DisciplineFact::STATE_SANCTIONED) {
                continue;
            }
            if (in_array($f->state, [DisciplineFact::STATE_ELIGIBLE, DisciplineFact::STATE_RESERVED], true)) {
                $reg = DisciplineFactRegistry::regulatory($f, $market, $today);
                if ($reg['status'] === 'within' && $reg['deadline'] <= $limit) {
                    $items[] = $this->item('prescription', $f->procedure_id, (int) $f->employee_id, $names, $reg['deadline'], [$label]);
                }
            }
        }
        $late = CarbonImmutable::parse($today)->subDays(self::RECEIPT_DAYS)->toDateString();
        foreach (DisciplineSanction::query()->where('company_id', $company->id)->where('status', DisciplineSanction::STATUS_NOTIFIED)->whereNull('received_on')
            ->whereIn('notification_mode', self::RECEIPT_TRACKED)->where('notified_on', '<=', $late)
            ->when($exceptEmployeeId, fn ($q) => $q->where('employee_id', '!=', $exceptEmployeeId))->limit(300)->get() as $s) {
            $items[] = $this->item('receipt', $s->case_id, (int) $s->employee_id, $names, null, [__('discipline.queue.sent_on', ['date' => $s->notified_on->translatedFormat('j M Y')])]);
        }
        $rank = ['blocked' => 0, 'requalified' => 1, 'contest' => 2, 'deadline' => 3, 'prescription' => 4, 'receipt' => 5];
        usort($items, fn ($a, $b) => [$rank[$a['kind']], $a['due'] ?? '9999'] <=> [$rank[$b['kind']], $b['due'] ?? '9999']);

        return $items;
    }

    private function item(string $kind, ?int $caseId, int $employeeId, array $names, ?string $due, array $details = []): array
    {
        return ['kind' => $kind, 'label' => __('discipline.queue.kind.'.$kind), 'case_id' => $caseId, 'employee_id' => $employeeId,
            'employee' => $names[$employeeId] ?? '—', 'due' => $due, 'details' => $details];
    }

    /** @return array<int, string> */
    private function names(int $companyId): array
    {
        return \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $companyId)->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)])->all();
    }
}
