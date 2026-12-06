<?php

namespace App\Modules\Workforce\Departures;

use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Compliance\NoticeControl;
use App\Modules\Workforce\ReadModels\LeaveBalanceReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * ADR-941 (ADR-937 P2-A) — what the « Préparer le départ » assistant asks and shows, BY MOTIF, on top of the ADR-940
 * engine (no second engine) :
 *   fields       the dated facts each motif needs (a fixed-term end asks nothing of a dismissal) ;
 *   validations  the decisions still to take, derived from what is recorded (never ticked by hand) ;
 *   preview      read-only : notice, contract, what other modules still hold at the date, and the financial items — the
 *                ones already known (amounts only with the compensation permission) and the ones P2-B will compute.
 *                No amount is invented ; nothing here is a final pay statement, and no legal rule is validated.
 */
final class DeparturePreparation
{
    /** motif → dated facts : required (true) or optional (false) */
    public const FIELDS = [
        'resignation' => ['notified_at' => true],
        'dismissal' => ['interview_at' => true, 'notified_at' => true],
        'end_of_fixed_term' => [],
        'conventional_break' => ['agreement_signed_at' => true, 'homologation_at' => false],
        'trial_period_end' => ['notified_at' => true],
        'retirement' => ['notified_at' => false],
        'other' => [],
    ];

    /** motifs whose notice is assessed by NoticeControl (ADR-928) */
    private const NOTICE = ['resignation', 'dismissal'];

    /** @return array{details: array<string, ?string>, validations: list<array{key: string, done: bool}>} */
    public static function details(Employee $e, string $kind, array $d, string $date): array
    {
        $details = [];
        foreach (self::FIELDS[$kind] ?? [] as $field => $required) {
            $v = $d[$field] ?? ($d['details'][$field] ?? null);
            $v = $v ? CarbonImmutable::parse($v)->toDateString() : null;
            if ($required && $v === null) {
                throw ValidationException::withMessages([$field => [__('departures.field_required.'.$field)]]);
            }
            if ($v !== null && $v > $date && $field !== 'homologation_at') {
                throw ValidationException::withMessages([$field => [__('departures.fact_after_exit')]]);
            }
            $details[$field] = $v;
        }
        if ($kind === 'dismissal' && $details['interview_at'] > $details['notified_at']) {
            throw ValidationException::withMessages(['notified_at' => [__('departures.notified_before_interview')]]);
        }
        if ($kind === 'conventional_break' && ! empty($details['homologation_at']) && $date <= $details['homologation_at']) {
            throw ValidationException::withMessages(['homologation_at' => [__('departures.end_after_homologation')]]); // L1237-13
        }
        if ($kind === 'end_of_fixed_term') {
            $c = self::contract($e);
            if (! $c || $c->contract_type !== 'cdd') {
                throw ValidationException::withMessages(['end_kind' => [__('departures.not_fixed_term')]]);
            }
        }

        return ['details' => $details, 'validations' => self::validations($kind, $details)];
    }

    /** Decisions still to take — derived from the recorded facts. */
    public static function validations(string $kind, array $details): array
    {
        $v = [];
        if ($kind === 'conventional_break') {
            $v[] = ['key' => 'homologation', 'done' => ! empty($details['homologation_at'])];
        }
        if ($kind === 'dismissal') {
            $v[] = ['key' => 'interview_held', 'done' => ! empty($details['interview_at'])];
            $v[] = ['key' => 'letter_notified', 'done' => ! empty($details['notified_at'])];
        }
        $v[] = ['key' => 'final_pay', 'done' => false]; // P2-B — never claimed done here

        return $v;
    }

    /** Read-only preview of a draft departure (the assistant's steps 2 to 4). */
    public static function preview(Company $company, Employee $e, array $draft, User $actor): array
    {
        $kind = in_array($draft['end_kind'] ?? null, DepartureService::KINDS, true) ? $draft['end_kind'] : 'other';
        $contract = self::contract($e);
        $date = $draft['termination_date'] ?? ($kind === 'end_of_fixed_term' ? $contract?->end_date?->toDateString() : null);
        $notice = in_array($kind, self::NOTICE, true) && $date
            ? array_intersect_key(NoticeControl::assess($e, $kind, $draft['notified_at'] ?? null, $date), array_flip(['required_end', 'required_months', 'required_days', 'shortened', 'status']))
            : null;
        $canPay = $actor->hasCompanyPermission($company, 'workforce.compensation_read');
        $m = $e->user_id ? Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->first() : null;

        return [
            'kind' => $kind,
            'fields' => self::FIELDS[$kind],
            'suggested_date' => $date,
            'contract' => $contract ? ['type' => $contract->contract_type, 'start_date' => $contract->start_date?->toDateString(), 'end_date' => $contract->end_date?->toDateString(), 'status' => $contract->status] : null,
            'notice' => $notice,
            'impacts' => $date ? app(DepartureService::class)->impacts($e, $date) + ['open_amendments' => self::openAmendments($e), 'draft_contracts' => self::drafts($e)] : null,
            'finance' => self::finance($e, $kind, $date, $contract, $canPay),
            'validations' => self::validations($kind, array_map(fn () => null, self::FIELDS[$kind]) + array_intersect_key($draft, self::FIELDS[$kind])),
            'is_owner' => (bool) $m?->isOwner(),
            'has_account' => $m !== null,
        ];
    }

    /** Known elements (amounts only with the compensation permission) and the items P2-B will compute — never an invented amount. */
    private static function finance(Employee $e, string $kind, ?string $date, ?EmploymentContract $c, bool $canPay): array
    {
        $known = [];
        if ($e->hire_date && $date) {
            $d = $e->hire_date->diff(CarbonImmutable::parse($date)->addDay());
            $known[] = ['key' => 'seniority', 'value' => ['years' => $d->y, 'months' => $d->m]];
        }
        $leave = collect(LeaveBalanceReadModel::forEmployee((int) $e->company_id, (int) $e->id))
            ->map(fn ($b) => ['type' => $b['leave_type_name'] ?? $b['leave_type_code'] ?? '', 'available_days' => round(((int) ($b['usable'] ?? $b['available'] ?? 0)) / 100, 2)])->values()->all();
        $known[] = ['key' => 'leave_balance', 'value' => $leave];
        if ($c) {
            $pay = $canPay ? $c->currentCompensation : null; // never read without the compensation permission
            $known[] = ['key' => 'pay_basis', 'value' => $pay
                ? ['compensation_type' => $pay->compensation_type, 'base_salary_cents' => $pay->base_salary_cents, 'hourly_rate_cents' => $pay->hourly_rate_cents, 'currency' => $pay->currency]
                : null, 'restricted' => ! $canPay];
        }
        $toCompute = ['final_salary', 'paid_leave_indemnity'];
        $toCompute = array_merge($toCompute, match ($kind) {
            'dismissal' => ['dismissal_indemnity', 'notice_indemnity'],
            'conventional_break' => ['break_indemnity'],
            'end_of_fixed_term' => ['end_of_contract_indemnity'],
            'retirement' => ['retirement_indemnity'],
            default => [],
        });

        return ['known' => $known, 'to_compute' => array_map(fn ($k) => ['key' => $k, 'status' => 'p2b'], $toCompute), 'final' => false];
    }

    private static function contract(Employee $e): ?EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED])->orderByDesc('start_date')->first();
    }

    private static function openAmendments(Employee $e): int
    {
        return \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', ['draft', 'to_sign', 'signed'])->count(); // signed but not effective yet : a decision pending
    }

    private static function drafts(Employee $e): int
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->where('status', EmploymentContract::STATUS_DRAFT)->count();
    }
}
