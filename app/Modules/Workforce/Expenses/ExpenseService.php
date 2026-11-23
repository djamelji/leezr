<?php

namespace App\Modules\Workforce\Expenses;

use App\Core\Audit\AuditLogger;
use App\Core\Live\StaleVersionException;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-873 — expense reports. The employee submits (date not in the future, within 90 days, positive amount, currency
 * of the company's market); the requester can cancel while pending; a manager with `workforce.expenses_approve`
 * over the employee decides (never one's own, never the AI); approved amounts flow into the payroll variables file.
 */
final class ExpenseService
{
    public const MAX_CENTS = 1_000_000; // 10 000.00 per line (sanity bound)

    public function submit(Employee $me, array $d): Expense
    {
        $day = CarbonImmutable::parse($d['spent_on']);
        $errors = [];
        if ($day->isFuture()) {
            $errors['spent_on'] = __('expenses.no_future');
        } elseif ($day->lt(CarbonImmutable::today()->subDays(90))) {
            $errors['spent_on'] = __('expenses.too_old');
        }
        if (! in_array($d['category'] ?? null, Expense::CATEGORIES, true)) {
            $errors['category'] = __('expenses.bad_category');
        }
        $cents = (int) round(((float) $d['amount']) * 100);
        if ($cents <= 0 || $cents > self::MAX_CENTS) {
            $errors['amount'] = __('expenses.bad_amount');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $company = Company::query()->where('id', $me->company_id)->first();
        $currency = \App\Core\Markets\Market::query()->where('key', $company?->market_key)->value('currency') ?? 'EUR';
        $e = Expense::query()->create(['company_id' => $me->company_id, 'employee_id' => $me->id, 'spent_on' => $day->toDateString(), 'category' => $d['category'],
            'amount_cents' => $cents, 'currency' => $currency, 'description' => trim((string) $d['description']), 'status' => 'submitted', 'lock_version' => 0]);
        $this->audit($e, 'submitted');

        return $e;
    }

    public function cancel(Expense $e, Employee $me, int $expectedVersion): Expense
    {
        return $this->transition($e, $expectedVersion, function (Expense $x) use ($me) {
            if ((int) $x->employee_id !== (int) $me->id || $x->status !== 'submitted') {
                throw new \DomainException(__('expenses.not_cancellable'));
            }
            $x->status = 'cancelled';
        }, 'cancelled');
    }

    public function decide(Expense $e, User $manager, bool $approve, int $expectedVersion, ?string $reason): Expense
    {
        return $this->transition($e, $expectedVersion, function (Expense $x) use ($manager, $approve, $reason) {
            if ($x->status !== 'submitted') {
                throw new \DomainException(__('expenses.already_decided'));
            }
            $x->forceFill(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $manager->id, 'decided_at' => now(), 'decision_reason' => $reason]);
        }, $approve ? 'approved' : 'rejected');
    }

    private function transition(Expense $e, int $expected, callable $mutate, string $action): Expense
    {
        return DB::transaction(function () use ($e, $expected, $mutate, $action) {
            $x = Expense::query()->where('company_id', $e->company_id)->where('id', $e->id)->lockForUpdate()->firstOrFail();
            if ((int) $x->lock_version !== $expected) {
                throw new StaleVersionException($x, $expected);
            }
            $mutate($x);
            $x->save();
            $this->audit($x, $action);

            return $x;
        });
    }

    private function audit(Expense $e, string $action): void
    {
        try {
            app(AuditLogger::class)->logCompany($e->company_id, 'workforce.expense.'.$action, 'expense', (string) $e->id, ['diffAfter' => ['status' => $e->status, 'amount_cents' => $e->amount_cents, 'category' => $e->category]]);
        } catch (\Throwable) {
        }
    }
}
