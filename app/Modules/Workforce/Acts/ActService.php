<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Workforce finalisation Lot 1 (ADR-907) — the ONE universal engine of acts / services performed : no sector, no
 * country in it. A quantity of an act type on a day, priced with the rate in force THAT day (person > position >
 * company, dated), validated by someone else (never oneself), contestable, cancellable, rectifiable (never deleted),
 * guarded against duplicates by an external reference. Tracking acts never removes a time-tracking obligation : it is
 * an additional dimension (TimePolicyResolver `acts`).
 */
final class ActService
{
    public function rateAt(Employee $e, int $actTypeId, string $date): ?ActRate
    {
        $q = fn (string $scope, ?int $id) => ActRate::withoutGlobalScopes()->where('company_id', $e->company_id)->where('act_type_id', $actTypeId)
            ->where('scope', $scope)->where('scope_id', $id)->whereDate('effective_from', '<=', $date)
            ->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))->orderByDesc('effective_from')->first();
        $jobRole = \App\Modules\Workforce\Contract\Amendments\ContractSituation::at($e, $date)['values']['job_role_id'] ?? $e->job_role_id;

        return $q('employee', $e->id) ?? ($jobRole ? $q('job_role', (int) $jobRole) : null) ?? $q('company', null);
    }

    /** @return array{record: ActRecord, possible_duplicate: bool} */
    public function declare(Employee $e, int $actTypeId, string $date, float $quantity, ?string $reference, ?string $note, User $by): array
    {
        $day = CarbonImmutable::parse($date)->toDateString();
        $type = ActType::withoutGlobalScopes()->where('company_id', $e->company_id)->where('id', $actTypeId)->where('is_active', true)->first();
        if (! $type) {
            throw new ActException(__('acts.unknown_type'), 'type');
        }
        if ($day > now()->toDateString()) {
            throw new ActException(__('acts.future'), 'date');
        }
        if ($quantity <= 0 || $quantity > 10000) {
            throw new ActException(__('acts.quantity'), 'quantity');
        }
        if (! (TimePolicyResolver::at($e, $day)['acts'] ?? false)) {
            throw new ActException(__('acts.not_tracked'), 'acts');
        }
        $reference = $reference !== null && trim($reference) !== '' ? mb_substr(trim($reference), 0, 80) : null;
        if ($reference && ActRecord::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->where('act_type_id', $type->id)->where('reference', $reference)->whereNotIn('status', ['cancelled', 'rectified'])->exists()) {
            throw new ActException(__('acts.duplicate', ['reference' => $reference]), 'reference');
        }
        $possible = ! $reference && ActRecord::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->where('act_type_id', $type->id)->whereDate('date', $day)->where('quantity', $quantity)->whereIn('status', ActRecord::LIVE)->exists();

        $rate = $this->rateAt($e, $type->id, $day);
        $r = ActRecord::withoutGlobalScopes()->create([
            'company_id' => $e->company_id, 'employee_id' => $e->id, 'act_type_id' => $type->id, 'date' => $day, 'quantity' => round($quantity, 2),
            'unit_amount_cents' => $rate?->amount_cents, 'currency' => $rate?->currency, 'rate_id' => $rate?->id,
            'total_cents' => $rate ? (int) round($rate->amount_cents * $quantity) : null, 'status' => 'declared',
            'reference' => $reference, 'note' => $note ? mb_substr($note, 0, 500) : null, 'declared_by' => $by->id,
        ]);
        $this->audit($r, 'workforce.act_declared', $by, ['possible_duplicate' => $possible]);

        return ['record' => $r, 'possible_duplicate' => $possible];
    }

    public function decide(ActRecord $r, User $by, bool $approve, ?string $reason, int $expectedVersion): ActRecord
    {
        return DB::transaction(function () use ($r, $by, $approve, $reason, $expectedVersion) {
            $r = ActRecord::withoutGlobalScopes()->where('company_id', $r->company_id)->lockForUpdate()->findOrFail($r->id);
            if ($r->lock_version !== $expectedVersion) {
                throw new ActException(__('acts.version'), 'version');
            }
            if (! in_array($r->status, ['declared', 'contested'], true)) {
                throw new ActException(__('acts.not_pending'), 'status');
            }
            if ($this->isSelf($r, $by)) {
                throw new ActException(__('acts.not_self'), 'self');
            }
            if ($approve && $r->unit_amount_cents === null) {
                // the rate may have been set since the declaration : priced at the date of the act, never today
                $rate = $this->rateAt(Employee::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $r->employee_id)->firstOrFail(), $r->act_type_id, $r->date->toDateString());
                if (! $rate) {
                    throw new ActException(__('acts.no_rate'), 'rate');
                }
                $r->fill(['unit_amount_cents' => $rate->amount_cents, 'currency' => $rate->currency, 'rate_id' => $rate->id, 'total_cents' => (int) round($rate->amount_cents * $r->quantity)]);
            }
            if (! $approve && mb_strlen(trim((string) $reason)) < 3) {
                throw new ActException(__('acts.reason_required'), 'reason');
            }
            $before = $r->status;
            $r->fill(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_reason' => $reason ? mb_substr($reason, 0, 500) : null,
                'lock_version' => $r->lock_version + 1])->save();
            $this->audit($r, $approve ? 'workforce.act_approved' : 'workforce.act_rejected', $by, ['from' => $before, 'reason' => $reason]);

            return $r;
        });
    }

    /** The person contests a decision on their own act (approved quantity or rejection) : back to a pending decision. */
    public function contest(ActRecord $r, User $by, string $reason): ActRecord
    {
        if (! $this->isSelf($r, $by)) {
            throw new ActException(__('acts.contest_own'), 'self');
        }
        if (! in_array($r->status, ['approved', 'rejected'], true) || mb_strlen(trim($reason)) < 3) {
            throw new ActException(__('acts.contest_invalid'), 'status');
        }
        $before = $r->status;
        $r->fill(['status' => 'contested', 'decision_reason' => mb_substr($reason, 0, 500), 'lock_version' => $r->lock_version + 1])->save();
        $this->audit($r, 'workforce.act_contested', $by, ['from' => $before, 'reason' => $reason]);

        return $r;
    }

    public function cancel(ActRecord $r, User $by, bool $manager, ?string $reason): ActRecord
    {
        $own = $this->isSelf($r, $by) || (int) $r->declared_by === (int) $by->id;
        if (! in_array($r->status, ['declared', 'contested', 'approved'], true) || ($r->status !== 'declared' && ! $manager) || (! $own && ! $manager)) {
            throw new ActException(__('acts.cannot_cancel'), 'status');
        }
        if ($r->status === 'approved' && mb_strlen(trim((string) $reason)) < 3) {
            throw new ActException(__('acts.reason_required'), 'reason');
        }
        $before = $r->status;
        $r->fill(['status' => 'cancelled', 'decision_reason' => $reason ? mb_substr($reason, 0, 500) : $r->decision_reason, 'lock_version' => $r->lock_version + 1])->save();
        $this->audit($r, 'workforce.act_cancelled', $by, ['from' => $before, 'reason' => $reason]);

        return $r;
    }

    /** A correction is a NEW record pointing to the corrected one (kept, `rectified`) ; validated when a manager rectifies. */
    public function rectify(ActRecord $r, User $by, float $quantity, string $reason): ActRecord
    {
        if (! in_array($r->status, ['approved', 'contested', 'declared'], true) || mb_strlen(trim($reason)) < 3 || $quantity <= 0) {
            throw new ActException(__('acts.cannot_rectify'), 'status');
        }
        if ($this->isSelf($r, $by)) {
            throw new ActException(__('acts.not_self'), 'self');
        }

        return DB::transaction(function () use ($r, $by, $quantity, $reason) {
            $r->fill(['status' => 'rectified', 'lock_version' => $r->lock_version + 1])->save();
            $n = $r->replicate(['created_at', 'updated_at']);
            $n->fill(['quantity' => round($quantity, 2), 'total_cents' => $r->unit_amount_cents !== null ? (int) round($r->unit_amount_cents * $quantity) : null,
                'status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_reason' => mb_substr($reason, 0, 500), 'corrects_id' => $r->id,
                'reference' => $r->reference ? mb_substr($r->reference.'·r'.$r->id, 0, 80) : null, 'lock_version' => 0])->save();
            $this->audit($n, 'workforce.act_rectified', $by, ['corrects' => $r->id, 'from_quantity' => $r->quantity, 'to_quantity' => $quantity, 'reason' => $reason]);

            return $n;
        });
    }

    /** Approved totals of a person over a period, per act type and currency ; pending and contested counted apart. */
    public function summary(int $companyId, int $employeeId, string $from, string $to): array
    {
        $rows = ActRecord::withoutGlobalScopes()->with('type')->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereBetween('date', [$from, $to])->get();
        $approved = $rows->where('status', 'approved');

        return [
            'by_type' => $approved->groupBy(fn ($r) => $r->act_type_id.'|'.$r->currency)->map(fn ($g) => ['act_type_id' => $g->first()->act_type_id,
                'name' => $g->first()->type?->name, 'unit' => $g->first()->type?->unit, 'quantity' => round($g->sum('quantity'), 2), 'total_cents' => (int) $g->sum('total_cents'),
                'currency' => $g->first()->currency])->values()->all(),
            'total_by_currency' => $approved->groupBy('currency')->map(fn ($g) => (int) $g->sum('total_cents'))->all(),
            'pending' => $rows->where('status', 'declared')->count(), 'contested' => $rows->where('status', 'contested')->count(),
            'unpriced' => $rows->whereIn('status', ActRecord::LIVE)->whereNull('unit_amount_cents')->count(),
        ];
    }

    /**
     * Export of a period : `payroll` = remuneration variables of SALARIED people (to the payroll preparation) ;
     * `settlement` = services to settle for independents / contractors (to their invoices). Never mixed.
     */
    public function export(int $companyId, string $from, string $to, string $kind, ?array $visibleIds = null): array
    {
        $people = Employee::withoutGlobalScopes()->where('company_id', $companyId)->when($visibleIds !== null, fn ($q) => $q->whereIn('id', $visibleIds))->get()->keyBy('id');
        $rows = [];
        foreach (ActRecord::withoutGlobalScopes()->with('type')->where('company_id', $companyId)->where('status', 'approved')
            ->whereBetween('date', [$from, $to])->whereIn('employee_id', $people->keys())->orderBy('employee_id')->orderBy('date')->get() as $r) {
            $p = $people[$r->employee_id];
            // ADR-910 R6 (GA-19) — a status to confirm is exported nowhere (neither salary variables nor services to settle)
            if ($p->workerStatus() === 'to_confirm' || ($kind === 'payroll') !== $p->isSalaried()) {
                continue;
            }
            $rows[] = ['employee_number' => $p->employee_number, 'name' => trim($p->first_name.' '.$p->last_name), 'status' => $p->worker_status ?? 'employee',
                'date' => $r->date->toDateString(), 'act' => $r->type?->key, 'act_name' => $r->type?->name, 'quantity' => $r->quantity,
                'unit_amount' => $r->unit_amount_cents / 100, 'total' => $r->total_cents / 100, 'currency' => $r->currency, 'reference' => $r->reference, 'record_id' => $r->id];
        }

        return $rows;
    }

    /** Catalogue : create / update a type (its key never changes once created). */
    public function saveType(int $companyId, ?int $id, array $d): ActType
    {
        $type = $id ? ActType::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->firstOrFail() : new ActType(['company_id' => $companyId]);
        $key = $type->key ?: ($d['key'] ?? \Illuminate\Support\Str::slug($d['name'], '_'));
        if (! $id && ActType::withoutGlobalScopes()->where('company_id', $companyId)->where('key', $key)->exists()) {
            throw new ActException(__('acts.type_exists'), 'name');
        }
        $type->fill(['key' => $key, 'name' => $d['name'], 'unit' => $d['unit'] ?? null, 'description' => $d['description'] ?? null,
            'is_active' => $d['is_active'] ?? true, 'source' => $type->source ?? (($d['preset'] ?? false) ? 'jobdomain_preset' : 'company')])->save();
        app(AuditLogger::class)->logCompany($companyId, $id ? 'workforce.act_type_updated' : 'workforce.act_type_created', 'act_type', (string) $type->id, ['metadata' => $type->only(['key', 'name', 'unit', 'is_active'])]);

        return $type;
    }

    /** A new DATED rate ; the open rate of the same scope ends the day before (history kept, never overwritten). */
    public function saveRate(int $companyId, array $d, User $by): ActRate
    {
        $scopeId = $d['scope'] === 'company' ? null : (int) ($d['scope_id'] ?? 0);
        $from = CarbonImmutable::parse($d['effective_from'])->toDateString();
        $same = fn () => ActRate::withoutGlobalScopes()->where('company_id', $companyId)->where('act_type_id', $d['act_type_id'])->where('scope', $d['scope'])->where('scope_id', $scopeId);
        $rate = DB::transaction(function () use ($companyId, $d, $scopeId, $from, $same, $by) {
            if ($same()->whereDate('effective_from', '>=', $from)->exists()) {
                throw new ActException(__('acts.rate_overlap'), 'effective_from');
            }
            $same()->whereNull('effective_to')->whereDate('effective_from', '<', $from)->update(['effective_to' => CarbonImmutable::parse($from)->subDay()->toDateString()]);

            return ActRate::withoutGlobalScopes()->create(['company_id' => $companyId, 'act_type_id' => $d['act_type_id'], 'scope' => $d['scope'], 'scope_id' => $scopeId,
                'amount_cents' => (int) round($d['amount'] * 100), 'currency' => strtoupper($d['currency'] ?? \App\Core\Markets\MarketCurrency::ofCompany($companyId)),
                'effective_from' => $from, 'reason' => $d['reason'] ?? null, 'created_by' => $by->id]);
        });
        app(AuditLogger::class)->logCompany($companyId, 'workforce.act_rate_created', 'act_rate', (string) $rate->id, ['metadata' => $rate->only(['act_type_id', 'scope', 'scope_id', 'amount_cents', 'currency', 'effective_from'])]);

        return $rate;
    }

    /** The person's STATUS (employee / independent / contractor), audited. */
    /**
     * ADR-910 R6 — set the declared status ; a status incoherent with the current contract stays « to confirm » unless the
     * person deciding confirms it explicitly, with a reason, for THAT contract (recorded, audited, never automatic).
     */
    public function setStatus(Employee $e, string $status, ?string $reason, bool $confirmIncoherence = false, ?int $actorId = null): void
    {
        $before = $e->worker_status ?? 'employee';
        $meta = $e->metadata ?? [];
        unset($meta['worker_status_confirmation']);
        $e->forceFill(['worker_status' => $status, 'metadata' => $meta])->save();
        if ($e->fresh()->workerStatus() === 'to_confirm' && $confirmIncoherence) {
            if (mb_strlen(trim((string) $reason)) < 5) {
                throw new ActException(__('acts.status_confirm_reason'), 'reason');
            }
            $meta['worker_status_confirmation'] = ['status' => $status, 'contract_id' => $e->currentContract()->value('id'), 'reason' => trim($reason), 'by' => $actorId, 'at' => now()->toIso8601String()];
            $e->forceFill(['metadata' => $meta])->save();
        }
        app(AuditLogger::class)->logCompany((int) $e->company_id, 'workforce.worker_status_changed', 'employee', (string) $e->id,
            ['actorId' => $actorId, 'metadata' => ['from' => $before, 'to' => $status, 'reason' => $reason, 'incoherence_confirmed' => isset($meta['worker_status_confirmation']), 'effective' => $e->fresh()->workerStatus()]]);
    }

    private function isSelf(ActRecord $r, User $by): bool
    {
        return Employee::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $r->employee_id)->value('user_id') === $by->id;
    }

    private function audit(ActRecord $r, string $action, User $by, array $meta): void
    {
        app(AuditLogger::class)->logCompany(companyId: (int) $r->company_id, action: $action, targetType: 'act_record', targetId: (string) $r->id,
            options: ['metadata' => $meta + ['category' => 'workforce.acts', 'employee_id' => $r->employee_id, 'quantity' => $r->quantity, 'total_cents' => $r->total_cents], 'actorId' => $by->id]);
    }
}
