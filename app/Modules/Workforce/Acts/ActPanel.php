<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Illuminate\Http\Request;

/**
 * Read side of the acts (ADR-907) and the one place that withholds their amounts (ADR-966.17, decision D3) : rates,
 * unit amounts, totals, currency and compensation type are individual pay, shown only to a reader of pay or to the
 * person herself ; acts, quantities, dates and statuses stay visible within the perimeter.
 */
final class ActPanel
{
    public function __construct(private readonly ActService $acts) {}

    /** The panel of one person's acts for a period ; amounts withheld when $masked (ADR-966.17). */
    public function payload(Employee $e, string $from, string $to, bool $masked = false): array
    {
        if (! \App\Core\System\SchemaGate::ready('acts')) { // migration pending : the panel says so, never a 500
            return ['schema_pending' => true, 'amounts_masked' => $masked, 'worker_status' => 'employee', 'status_warnings' => [], 'acts_tracked' => false, 'tracking' => 'clock', 'compensation_type' => null, 'from' => $from, 'to' => $to, 'types' => [], 'records' => [], 'summary' => ['by_type' => [], 'total_by_currency' => [], 'pending' => 0, 'contested' => 0, 'unpriced' => 0]];
        }
        $p = TimePolicyResolver::at($e);
        $plan = $e->currentContract ? \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->where('contract_id', $e->currentContract->id)->orderByDesc('effective_from')->first() : null;
        $summary = $this->acts->summary((int) $e->company_id, $e->id, $from, $to);
        if ($masked) {
            $summary['by_type'] = array_map(fn (array $t) => array_merge($t, ['total_cents' => null]), $summary['by_type']);
            $summary['total_by_currency'] = [];
        }

        return [
            'amounts_masked' => $masked,
            'worker_status' => $e->worker_status ?: 'employee', 'effective_status' => $e->workerStatus(), 'status_warnings' => self::statusWarnings($e), 'acts_tracked' => (bool) ($p['acts'] ?? false), 'tracking' => $p['tracking'] ?? 'clock',
            'compensation_type' => $masked ? null : $plan?->compensation_type, 'from' => $from, 'to' => $to,
            'types' => ActType::withoutGlobalScopes()->where('company_id', $e->company_id)->where('is_active', true)->orderBy('name')->get(['id', 'key', 'name', 'unit'])
                ->map(fn ($t) => $t->toArray() + ['rate' => ($r = $this->acts->rateAt($e, $t->id, now()->toDateString())) ? ['amount_cents' => $masked ? null : $r->amount_cents, 'currency' => $masked ? null : $r->currency, 'scope' => $masked ? null : $r->scope, 'priced' => true] : null])->values(),
            'records' => ActRecord::withoutGlobalScopes()->with('type:id,name,unit')->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->whereBetween('date', [$from, $to])->orderByDesc('date')->orderByDesc('id')->limit(200)->get()
                ->map(fn (ActRecord $r) => self::shown($r, $masked))->values(),
            'summary' => $summary,
        ];
    }

    /** ADR-966.17 — an act record as shown : without its amounts when the reader may not see pay. */
    public static function shown(ActRecord $r, bool $masked): ActRecord|array
    {
        return $masked ? array_merge($r->toArray(), ['unit_amount_cents' => null, 'total_cents' => null, 'currency' => null, 'priced' => $r->unit_amount_cents !== null]) : $r;
    }

    /**
     * ADR-966.18 (owner decision) — who may set an act rate : a rate is pay, so it needs workforce.compensation_manage AND
     * workforce.compensation_read (never set what one cannot read) on top of workforce.manage ; an individual rate only for
     * a person within the employee perimeter (checked on the person), a collective one (company, position) only with the
     * whole-company perimeter, since it pays everybody.
     */
    public static function rateRights(Request $request): array
    {
        $pay = WorkforceAccess::can($request, 'workforce.manage') && WorkforceAccess::canManageCompensation($request) && WorkforceAccess::canReadCompensation($request);

        return ['individual' => $pay, 'collective' => $pay && WorkforceAccess::hasViewAll($request, 'employee')];
    }

    /** Amounts withheld for this record : not the reader's own act, and no right to read pay. */
    public function masks(Request $request, ActRecord $r): bool
    {
        return ! WorkforceAccess::canReadCompensation($request)
            && (int) Employee::withoutGlobalScopes()->where('id', $r->employee_id)->value('user_id') !== (int) $request->user()->id;
    }

    /** Lot 1 — the person's STATUS (employee / independent / contractor) ; incompatibilities with the contract are said. */
    public static function statusWarnings(Employee $e): array
    {
        $c = $e->currentContract;
        $w = [];
        $status = $e->worker_status ?: 'employee';
        if ($status === 'employee' && $c?->contract_type === 'freelance') {
            $w[] = 'employee_with_freelance_contract';
        }
        if ($status !== 'employee' && $c && in_array($c->contract_type, ['cdi', 'cdd', 'alternance', 'stage'], true)) {
            $w[] = 'independent_with_employment_contract';
        }

        return $w;
    }
}
