<?php

namespace App\Modules\Workforce\Departures\Settlement;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\ExitSettlement;
use App\Core\Workforce\ExitSettlementItem;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-942 — the stored settlement of a departure and its controls :
 *   refresh      recompute (engine) ; a VALIDATED item is never recomputed : when its inputs changed it is flagged stale,
 *                and only a reopen (payroll validation right + reason) lets it be recomputed ;
 *   input        framed manual input (reason required), kept with its author and history ;
 *   validate     an item with an amount, nothing missing — payroll validation right ; reopen = the reverse, traced ;
 *   transmit     the validated items go to ONE open payroll period (draft / computed) covering the exit, else the next open
 *                one ; an item is never attached twice ; a validated / exported period is never modified ;
 *   present      amounts only with the compensation permission ; « provisional total » = gross, never a net.
 */
final class ExitSettlementService
{
    public function settlement(Employee $e): ?ExitSettlement
    {
        $dep = (array) ($e->metadata['departure'] ?? []);
        if (empty($dep['termination_date'])) {
            return null;
        }

        return ExitSettlement::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereDate('termination_date', $dep['termination_date'])->first();
    }

    public function refresh(Company $company, Employee $e, ?User $actor): ExitSettlement
    {
        $dep = (array) ($e->metadata['departure'] ?? []);
        if (empty($dep['termination_date'])) {
            throw ValidationException::withMessages(['departure' => [__('settlement.no_departure')]]);
        }

        return DB::transaction(function () use ($company, $e, $dep, $actor) {
            $s = ExitSettlement::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->whereDate('termination_date', $dep['termination_date'])->lockForUpdate()->first()
                ?? ExitSettlement::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'termination_date' => $dep['termination_date'],
                    'end_kind' => $dep['end_kind'] ?? 'other', 'inputs' => $this->carriedInputs($e)]);
            // a departure moved to another date : the previous settlement's unvalidated items are not carried, validated ones stay where they are
            $inputs = (array) $s->inputs;
            $fp = self::fingerprint($dep, $inputs, $e);
            $computed = ExitSettlementEngine::compute($company, $e, $dep, $inputs);
            foreach ($computed as $c) {
                $item = ExitSettlementItem::withoutGlobalScopes()->firstOrNew(['settlement_id' => $s->id, 'item_key' => $c['key']], ['company_id' => $e->company_id]);
                if ($item->exists && $item->state === 'validated') {
                    $stale = (int) $item->gross_cents !== (int) $c['gross_cents'] || $item->inputs_fingerprint !== $fp;
                    $item->justification = array_merge((array) $item->justification, ['stale' => $stale ? ['recomputed_cents' => $c['gross_cents'], 'state' => $c['state']] : null]);
                    $item->save();

                    continue;
                }
                $item->fill(['gross_cents' => $c['gross_cents'], 'state' => $c['state'], 'origin' => $c['origin'], 'justification' => $c['justification'],
                    'missing' => $c['missing'], 'inputs_fingerprint' => $fp])->save();
            }
            ExitSettlementItem::withoutGlobalScopes()->where('settlement_id', $s->id)->whereNotIn('item_key', array_column($computed, 'key'))
                ->where('state', '!=', 'validated')->whereNull('payroll_run_id')->delete(); // an item the motif no longer has
            $s->fill(['end_kind' => $dep['end_kind'] ?? 'other', 'inputs_fingerprint' => $fp, 'computed_at' => now(), 'computed_by' => $actor?->id])->save();

            return $s->fresh('items');
        });
    }

    /** a corrected exit date : the framed inputs of the previous settlement of this person are carried (their history kept) */
    private function carriedInputs(Employee $e): array
    {
        return (array) (ExitSettlement::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->orderByDesc('id')->value('inputs') ?? []);
    }

    public function input(Company $company, Employee $e, string $key, mixed $value, string $reason, ?string $label, User $actor): ExitSettlement
    {
        if (! array_key_exists($key, ExitSettlementEngine::INPUTS)) {
            throw ValidationException::withMessages(['key' => ['Unknown input.']]);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => [__('settlement.reason_required')]]);
        }
        $value = self::checkedValue($key, $value);
        $s = $this->settlement($e) ?? $this->refresh($company, $e, $actor);
        DB::transaction(function () use ($s, $key, $value, $reason, $label, $actor, $e) {
            $s = ExitSettlement::withoutGlobalScopes()->lockForUpdate()->find($s->id);
            $inputs = (array) $s->inputs;
            $before = $inputs[$key] ?? null;
            $inputs[$key] = ['value' => $value, 'reason' => trim($reason), 'label' => $label, 'by' => $actor->id, 'at' => now()->toIso8601String(),
                'history' => array_merge((array) ($before['history'] ?? []), $before ? [array_intersect_key($before, array_flip(['value', 'reason', 'by', 'at']))] : [])];
            $s->inputs = $inputs;
            $s->save();
            app(AuditLogger::class)->logCompany($e->company_id, 'exit_settlement.input', 'employee', (string) $e->id,
                ['actorId' => $actor->id, 'metadata' => ['key' => $key, 'reason' => trim($reason), 'had_previous' => (bool) $before, 'category' => 'workforce.payroll']]);
        });

        return $this->refresh($company, $e, $actor);
    }

    /** ADR-944 : an amount resting on a method no validated rule sets (manual_check) is validated only after an explicit manual verification */
    public function validate(Employee $e, string $key, User $actor, bool $manualCheckConfirmed = false): ExitSettlementItem
    {
        return DB::transaction(function () use ($e, $key, $actor, $manualCheckConfirmed) {
            $item = $this->item($e, $key, true);
            if (! in_array($item->state, ['computed', 'not_due', 'to_check'], true) || $item->gross_cents === null || ! empty($item->missing)) {
                throw ValidationException::withMessages(['item' => [__('settlement.not_validatable')]]);
            }
            $manual = ! empty($item->justification['manual_check']);
            if ($manual && ! $manualCheckConfirmed) {
                throw ValidationException::withMessages(['manual_check' => [__('settlement.manual_check_required')]]);
            }
            $item->history = array_merge((array) $item->history, [['action' => 'validated', 'by' => $actor->id, 'at' => now()->toIso8601String(), 'gross_cents' => $item->gross_cents, 'from_state' => $item->state]
                + ($manual ? ['manual_check_confirmed' => true] : [])]);
            $item->fill(['state' => 'validated', 'validated_by' => $actor->id, 'validated_at' => now()])->save();
            $this->audit($e, 'exit_settlement.validated', $actor, ['key' => $key, 'gross_cents' => $item->gross_cents]);

            return $item;
        });
    }

    public function reopen(Company $company, Employee $e, string $key, string $reason, User $actor): ExitSettlement
    {
        DB::transaction(function () use ($e, $key, $reason, $actor) {
            $item = $this->item($e, $key, true);
            if ($item->state !== 'validated') {
                throw ValidationException::withMessages(['item' => [__('settlement.not_validated')]]);
            }
            if ($item->payroll_run_id && ! in_array(PayrollRun::withoutGlobalScopes()->where('company_id', $e->company_id)->where('id', $item->payroll_run_id)->value('status'), [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED], true)) {
                throw ValidationException::withMessages(['item' => [__('settlement.locked_in_payroll')]]); // never a silent change of a validated period
            }
            if (mb_strlen(trim($reason)) < 5) {
                throw ValidationException::withMessages(['reason' => [__('settlement.reason_required')]]);
            }
            $item->history = array_merge((array) $item->history, [['action' => 'reopened', 'by' => $actor->id, 'at' => now()->toIso8601String(), 'reason' => trim($reason), 'gross_cents' => $item->gross_cents]]);
            $item->fill(['state' => 'to_check', 'validated_by' => null, 'validated_at' => null, 'payroll_run_id' => null, 'transmitted_at' => null, 'transmitted_by' => null])->save();
            $this->audit($e, 'exit_settlement.reopened', $actor, ['key' => $key, 'reason' => trim($reason)]);
        });

        return $this->refresh($company, $e, $actor);
    }

    /** @return array{run_id: int, attached: int, period: array} */
    public function transmit(Employee $e, User $actor): array
    {
        $s = $this->settlement($e) ?? throw ValidationException::withMessages(['settlement' => [__('settlement.no_settlement')]]);

        return DB::transaction(function () use ($s, $e, $actor) {
            $items = ExitSettlementItem::withoutGlobalScopes()->where('settlement_id', $s->id)->where('state', 'validated')->whereNull('payroll_run_id')
                ->where('gross_cents', '!=', 0)->lockForUpdate()->get(); // ADR-943 : a pro rata correction is negative
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['settlement' => [__('settlement.nothing_to_transmit')]]);
            }
            $date = $s->termination_date->toDateString();
            $open = [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED];
            $run = PayrollRun::withoutGlobalScopes()->where('company_id', $e->company_id)->whereIn('status', $open)
                ->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->orderBy('period_start')->lockForUpdate()->first()
                ?? PayrollRun::withoutGlobalScopes()->where('company_id', $e->company_id)->whereIn('status', $open)->whereDate('period_start', '>', $date)->orderBy('period_start')->lockForUpdate()->first();
            if (! $run) {
                throw ValidationException::withMessages(['settlement' => [__('settlement.no_open_period')]]);
            }
            foreach ($items as $item) {
                $item->history = array_merge((array) $item->history, [['action' => 'transmitted', 'by' => $actor->id, 'at' => now()->toIso8601String(), 'run_id' => $run->id]]);
                $item->fill(['payroll_run_id' => $run->id, 'transmitted_at' => now(), 'transmitted_by' => $actor->id])->save();
            }
            $this->audit($e, 'exit_settlement.transmitted', $actor, ['run_id' => $run->id, 'items' => $items->pluck('item_key')->all(), 'gross_cents' => (int) $items->sum('gross_cents')]);

            return ['run_id' => $run->id, 'attached' => $items->count(), 'period' => [$run->period_start->toDateString(), $run->period_end->toDateString()],
                'covers_exit' => $run->period_start->toDateString() <= $date && $run->period_end->toDateString() >= $date];
        });
    }

    /** The exit items a payroll period carries (export) — read by ExportPayrollUseCase. */
    public static function forRun(int $companyId, int $runId): array
    {
        return ExitSettlementItem::withoutGlobalScopes()->where('workforce_exit_settlement_items.company_id', $companyId)->where('payroll_run_id', $runId)->where('state', 'validated')
            ->join('workforce_exit_settlements as s', 's.id', '=', 'workforce_exit_settlement_items.settlement_id')
            ->get(['workforce_exit_settlement_items.id', 's.employee_id', 'item_key', 'gross_cents', 'validated_at', 'workforce_exit_settlement_items.origin'])
            ->map(fn ($i) => ['item_id' => $i->id, 'employee_id' => (int) $i->employee_id, 'key' => $i->item_key, 'gross_cents' => (int) $i->gross_cents,
                'validated_at' => $i->validated_at?->toIso8601String(), 'rule' => $i->origin['rule']['reference'] ?? null, 'amount_type' => 'gross'])->all();
    }

    public static function markExported(int $companyId, int $runId): void
    {
        ExitSettlementItem::withoutGlobalScopes()->where('company_id', $companyId)->where('payroll_run_id', $runId)->whereNull('exported_at')->update(['exported_at' => now()]);
    }

    public function present(?ExitSettlement $s, bool $canPay): ?array
    {
        if (! $s) {
            return null;
        }
        $items = $s->items()->withoutGlobalScopes()->orderBy('id')->get();
        $runs = PayrollRun::withoutGlobalScopes()->whereIn('id', $items->pluck('payroll_run_id')->filter())->get(['id', 'period_start', 'period_end', 'status'])->keyBy('id');
        $rows = $items->map(fn (ExitSettlementItem $i) => [
            'key' => $i->item_key, 'state' => $i->state, 'missing' => (array) $i->missing,
            'gross_cents' => $canPay ? $i->gross_cents : null,
            'origin' => ['demo' => (bool) ($i->origin['rule']['demo'] ?? false), 'method' => $i->origin['method'] ?? null, 'layer' => $i->origin['rule']['layer'] ?? null, 'reference' => $i->origin['rule']['reference'] ?? null, 'rule_status' => $i->origin['rule']['status'] ?? null, 'data' => $i->origin['data'] ?? null,
                'conventional' => $i->origin['conventional']['reference'] ?? null],
            'justification' => $canPay ? $i->justification : array_intersect_key((array) $i->justification, array_flip(['rule', 'conventional_rule', 'reason', 'hire_date', 'seniority_months', 'eligibility_months', 'decision', 'homologation_at', 'exception',
                'method', 'method_source', 'manual_check', 'requester', 'suspension_days', 'suspensions_in_amount', 'period', 'paid_from', 'paid_to', 'days_paid', 'days_period', 'notice_end', 'last_day', 'earned_minutes', 'taken_minutes', 'year'])),
            'stale' => ! empty($i->justification['stale']),
            'validated_at' => $i->validated_at?->toIso8601String(),
            'payroll' => $i->payroll_run_id ? ['run_id' => $i->payroll_run_id, 'period' => optional($runs->get($i->payroll_run_id), fn ($r) => [$r->period_start->toDateString(), $r->period_end->toDateString()]), 'run_status' => $runs->get($i->payroll_run_id)?->status, 'exported' => $i->exported_at !== null] : null,
            'history' => $canPay ? (array) $i->history : array_map(fn ($h) => array_intersect_key($h, array_flip(['action', 'at'])), (array) $i->history),
        ])->values()->all();
        $counted = $items->whereIn('state', ['computed', 'to_check', 'validated'])->whereNotNull('gross_cents'); // the exit month stays in the pre-payroll (in_payroll : never counted twice) ; its pro rata and the indemnities are

        return [
            'termination_date' => $s->termination_date->toDateString(), 'computed_at' => $s->computed_at?->toIso8601String(),
            'items' => $rows,
            'provisional_total_cents' => $canPay ? (int) $counted->sum('gross_cents') : null,
            'validated_total_cents' => $canPay ? (int) $items->where('state', 'validated')->sum('gross_cents') : null,
            'counts' => ['to_check' => $items->where('state', 'to_check')->count(), 'not_computable' => $items->where('state', 'not_computable')->count(),
                'computed' => $items->where('state', 'computed')->count(), 'validated' => $items->where('state', 'validated')->count(),
                'to_transmit' => $items->where('state', 'validated')->whereNull('payroll_run_id')->where('gross_cents', '!=', 0)->count(),
                'transmitted' => $items->whereNotNull('payroll_run_id')->count()],
            'inputs' => $canPay ? array_map(fn ($i) => array_intersect_key($i, array_flip(['value', 'reason', 'label', 'by', 'at', 'history'])), (array) $s->inputs) : null,
            'net' => null, // Leezr does not compute contributions and deductions : never a net amount
            'reconciliation' => $canPay ? self::reconciliation($items, $runs) : null,
        ];
    }

    /**
     * ADR-944 — how the two totals are made, each amount counted once :
     *   pre-payroll month (final_pay, in_payroll : the whole month, already in the pre-payroll — never transmitted)
     *   + exit regularisation (exit_month_proration, negative) + indemnities = the month really due + the exit sums ;
     *   « transmitted » = regularisation + indemnities sent to a payroll period ; « paid basis » = the pre-payroll month
     *   and the transmitted items whose period is EXPORTED (what the settlement receipt may list).
     */
    public static function reconciliation($items, $runs): array
    {
        $by = $items->keyBy('item_key');
        $base = $by->get('final_pay');
        $reg = $by->get('exit_month_proration');
        $baseCents = $base && $base->state === 'in_payroll' ? (int) $base->gross_cents : null;
        $regCents = $reg && $reg->gross_cents !== null ? (int) $reg->gross_cents : null;
        $indemnities = $items->whereNotIn('item_key', ['final_pay', 'exit_month_proration'])->whereNotNull('gross_cents')->where('gross_cents', '!=', 0)
            ->whereIn('state', ['computed', 'to_check', 'validated'])
            ->map(fn ($i) => ['key' => $i->item_key, 'cents' => (int) $i->gross_cents, 'state' => $i->state, 'transmitted' => $i->payroll_run_id !== null])->values();
        $transmitted = $items->whereNotNull('payroll_run_id');
        $baseRun = $base ? ($base->justification['run_id'] ?? null) : null;
        $companyId = (int) ($items->first()?->company_id ?? 0); // the settlement's own company : never another tenant's period
        $exported = fn ($runId) => $runId && PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)->where('id', (int) $runId)->value('status') === PayrollRun::STATUS_EXPORTED;
        $paid = ($baseCents !== null && $exported($baseRun) ? $baseCents : 0)
            + (int) $transmitted->filter(fn ($i) => ($runs->get($i->payroll_run_id)?->status) === PayrollRun::STATUS_EXPORTED)->sum('gross_cents');

        return [
            'pre_payroll_month_cents' => $baseCents,
            'regularisation_cents' => $regCents,
            'month_due_cents' => $baseCents !== null ? $baseCents + (int) $regCents : null,
            'indemnities' => $indemnities->all(),
            'indemnities_cents' => (int) $indemnities->sum('cents'),
            'exit_sums_cents' => (int) $regCents + (int) $indemnities->sum('cents'), // = the provisional total : the month itself is in the pre-payroll
            'transmitted_cents' => (int) $transmitted->sum('gross_cents'),
            'paid_basis_cents' => $paid,
            'month_exported' => $baseCents !== null && $exported($baseRun),
            'counted_once' => $items->pluck('item_key')->duplicates()->isEmpty() && ! $transmitted->contains('item_key', 'final_pay'),
        ];
    }

    private function item(Employee $e, string $key, bool $lock): ExitSettlementItem
    {
        $s = $this->settlement($e) ?? throw ValidationException::withMessages(['settlement' => [__('settlement.no_settlement')]]);
        $q = ExitSettlementItem::withoutGlobalScopes()->where('settlement_id', $s->id)->where('item_key', $key);

        return ($lock ? $q->lockForUpdate() : $q)->first() ?? throw ValidationException::withMessages(['item' => ['Unknown item.']]);
    }

    private static function checkedValue(string $key, mixed $v): mixed
    {
        return match (ExitSettlementEngine::INPUTS[$key]) {
            'cents' => is_numeric($v) && (int) $v >= 0 ? (int) $v : throw ValidationException::withMessages(['value' => [__('settlement.amount_invalid')]]),
            'list_cents' => is_array($v) && $v && count($v) <= 36 && collect($v)->every(fn ($x) => is_numeric($x) && (int) $x >= 0) ? array_map('intval', array_values($v)) : throw ValidationException::withMessages(['value' => [__('settlement.amount_invalid')]]),
            'enum' => in_array($v, ExitSettlementEngine::ENUMS[$key] ?? [], true) ? $v : throw ValidationException::withMessages(['value' => ['Unknown value.']]),
            'minutes' => is_numeric($v) && (int) $v >= 0 && (int) $v <= 100000 ? (int) $v : throw ValidationException::withMessages(['value' => [__('settlement.amount_invalid')]]),
        };
    }

    private static function fingerprint(array $dep, array $inputs, Employee $e): string
    {
        return hash('sha256', json_encode([array_intersect_key($dep, array_flip(['termination_date', 'end_kind', 'notice_decision', 'details', 'notice'])),
            array_map(fn ($i) => $i['value'] ?? null, $inputs), $e->hire_date?->toDateString()]));
    }

    private function audit(Employee $e, string $action, User $actor, array $meta): void
    {
        app(AuditLogger::class)->logCompany($e->company_id, $action, 'employee', (string) $e->id, ['actorId' => $actor->id, 'metadata' => $meta + ['category' => 'workforce.payroll']]);
    }
}
