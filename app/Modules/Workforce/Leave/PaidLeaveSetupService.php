<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-926 — the company sets the counting basis of its paid-leave type (ouvrables / ouvrés) and how its right is fixed
 * (inherited from the applicable rule, or its own more favourable figure). Nothing changes by itself :
 *   - the preview says the rule, the yearly right in the chosen basis and, when the basis changes, each person's balance
 *     converted (equivalence by the company's work days, rounded up : no right lost) ;
 *   - adopting writes the setup and, when the basis changes, ONE explicit adjustment per person (traced, idempotent) —
 *     past entries are never rewritten ; refused when a conversion is needed and not confirmed, or an own figure is below
 *     the rule.
 * A legacy type (no setup) counted the person's working days with a yearly figure : it is read as « ouvrés ».
 */
final class PaidLeaveSetupService
{
    public function preview(Company $company, LeaveType $type, string $basis, string $entitlement): array
    {
        abort_unless(in_array($basis, PaidLeaveRules::BASES, true) && in_array($entitlement, ['inherited', 'own'], true), 422);
        abort_unless($type->category === 'paid_leave' || $type->code === 'annual_leave', 422, __('leave.paid_leave_only'));
        $from = PaidLeaveRules::setup($type)['basis'] ?? 'ouvres';
        $workDays = PaidLeaveRules::workDays($company);
        $rule = PaidLeaveRules::rule($company, null, now()->toDateString());
        $legal = $rule['usable'] ? (int) ceil(round(PaidLeaveRules::toBasis($rule['annual_days'], $rule['basis'], $basis, $workDays) * 100, 4)) : null;
        // the type's current yearly figure, expressed in the chosen basis : a lawful customisation when above the rule
        $current = (int) round(PaidLeaveRules::toBasis($type->annual_entitlement_hundredths / 100, $from, $basis, $workDays) * 100);
        $own = $entitlement === 'own' ? $current : null;
        $people = $from === $basis ? [] : Employee::withoutGlobalScopes()->where('company_id', $company->id)->get(['id', 'first_name', 'last_name'])
            ->map(function ($e) use ($company, $type, $from, $basis, $workDays) {
                $available = (int) LeaveLedger::computeBalance($company->id, $e->id, $type->id)['available'];
                $converted = $available === 0 ? 0 : (int) ($available > 0 ? ceil(round(PaidLeaveRules::toBasis($available / 100, $from, $basis, $workDays) * 100, 4))
                    : floor(round(PaidLeaveRules::toBasis($available / 100, $from, $basis, $workDays) * 100, 4)));

                return ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name), 'available' => $available, 'converted' => $converted];
            })->filter(fn ($p) => $p['available'] !== 0)->values()->all();

        return ['basis' => $basis, 'from_basis' => $from, 'entitlement' => $entitlement, 'work_days' => $workDays, 'current' => PaidLeaveRules::setup($type),
            'rule' => array_intersect_key($rule, array_flip(['usable', 'basis', 'annual_days', 'layer', 'reference', 'effective_from', 'status', 'pending_review'])),
            'legal_annual_hundredths' => $legal, 'own_annual_hundredths' => $own, 'own_below_rule' => $own !== null && $legal !== null && $own < $legal,
            'current_annual_hundredths' => $current, 'current_more_favourable' => $entitlement === 'inherited' && $legal !== null && $current > $legal,
            'conversion_needed' => $people !== [], 'balances' => $people];
    }

    public function adopt(Company $company, LeaveType $type, string $basis, string $entitlement, bool $confirmConversion, int $actorId): array
    {
        $p = $this->preview($company, $type, $basis, $entitlement);
        // ADR-954.3 (P0) — following a rule that is not validated yet would acquire NOTHING (a lost month is never written
        // back) : refused ; the type keeps its current yearly figure (or the company sets its own) until the rule is validated
        if ($entitlement === 'inherited' && ! $p['rule']['usable']) {
            throw new \DomainException(__('leave.paid_leave_rule_not_validated'));
        }
        if ($p['own_below_rule']) {
            throw new \DomainException(__('leave.paid_leave_own_below_rule'));
        }
        if ($p['current_more_favourable']) { // following the rule would lower a more favourable right : keep it as the company's own
            throw new \DomainException(__('leave.paid_leave_current_more_favourable', ['current' => $p['current_annual_hundredths'] / 100, 'legal' => $p['legal_annual_hundredths'] / 100]));
        }
        if ($p['conversion_needed'] && ! $confirmConversion) {
            throw new \DomainException(__('leave.paid_leave_conversion_required'));
        }
        $at = now()->toIso8601String();

        return DB::transaction(function () use ($company, $type, $basis, $entitlement, $p, $at, $actorId) {
            $locked = LeaveType::withoutGlobalScopes()->where('company_id', $company->id)->lockForUpdate()->findOrFail($type->id);
            $meta = (array) ($locked->metadata ?? []);
            $meta['paid_leave'] = ['basis' => $basis, 'entitlement' => $entitlement, 'adopted_at' => $at, 'adopted_by' => $actorId, 'previous_basis' => $p['from_basis']];
            $locked->forceFill(['metadata' => $meta, 'counting_unit' => 'days'] + ($p['own_annual_hundredths'] !== null ? ['annual_entitlement_hundredths' => $p['own_annual_hundredths']] : []))->save();
            $adjusted = 0;
            foreach ($p['balances'] as $b) {
                $delta = $b['converted'] - $b['available'];
                if ($delta === 0) {
                    continue;
                }
                $args = ['companyId' => $company->id, 'employeeId' => $b['employee_id'], 'leaveTypeId' => $type->id, 'amount' => abs($delta), 'entryType' => LeaveLedgerEntry::TYPE_ADJUSTMENT,
                    'periodKey' => now()->format('Y-m'), 'correlationId' => (string) Str::uuid(), 'idempotencyKey' => "paid_leave_basis:{$type->id}:{$b['employee_id']}:{$at}",
                    'description' => "Paid leave basis {$p['from_basis']} → {$basis} : balance ".($b['available'] / 100)." → ".($b['converted'] / 100)." (×".($basis === 'ouvrables' ? '6/'.$p['work_days'] : $p['work_days'].'/6').')',
                    'actorType' => 'user', 'actorId' => $actorId, 'metadata' => ['paid_leave_conversion' => ['from' => $p['from_basis'], 'to' => $basis, 'before' => $b['available'], 'after' => $b['converted']]]];
                $delta > 0 ? LeaveLedger::credit(...$args) : LeaveLedger::debit(...$args);
                $adjusted++;
            }
            app(AuditLogger::class)->logCompany(companyId: $company->id, action: 'leave_type.paid_leave_setup', targetType: 'leave_type', targetId: (string) $type->id,
                options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.leave', 'basis' => $basis, 'from' => $p['from_basis'], 'entitlement' => $entitlement, 'balances_converted' => $adjusted]]);

            return ['setup' => $meta['paid_leave'], 'balances_converted' => $adjusted];
        });
    }
}
