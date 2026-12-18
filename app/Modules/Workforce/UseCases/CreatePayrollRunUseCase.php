<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class CreatePayrollRunUseCase
{
    public function execute(int $companyId, string $periodStart, string $periodEnd, int $actorId): PayrollRun
    {
        // Guard: module enabled
        if (! ModuleGate::isEnabledGlobally('workforce_payroll')) {
            throw new \DomainException(__('workforce_errors.module_workforce_payroll_is_not_enabled_for'));
        }

        // Guard: period_start < period_end
        $start = CarbonImmutable::parse($periodStart)->startOfDay();
        $end = CarbonImmutable::parse($periodEnd)->startOfDay();

        if ($start->gte($end)) {
            throw new \DomainException(__('payroll_period.end_before_start'));
        }

        return DB::transaction(function () use ($companyId, $start, $end, $actorId) {
            // A company also serialises the first two requests, when there is no payroll row to lock yet.
            Company::query()->lockForUpdate()->findOrFail($companyId);

            return $this->create($companyId, $start, $end, $actorId);
        });
    }

    private function create(int $companyId, CarbonImmutable $start, CarbonImmutable $end, int $actorId): PayrollRun
    {
        $idempotencyKey = "payroll:{$companyId}:{$start->format('Y-m-d')}:{$end->format('Y-m-d')}";

        $existing = PayrollRun::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('period_start', '<=', $end->toDateString())
            ->whereDate('period_end', '>=', $start->toDateString())
            ->lockForUpdate()
            ->first();

        if ($existing) {
            $exact = $existing->period_start->isSameDay($start) && $existing->period_end->isSameDay($end);
            throw new \DomainException(__($exact ? 'payroll_period.already_exists' : 'payroll_period.overlap', [
                'id' => $existing->id, 'from' => $existing->period_start->toDateString(), 'to' => $existing->period_end->toDateString(),
            ]));
        }

        $run = PayrollRun::create([
            'company_id' => $companyId,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'status' => PayrollRun::STATUS_DRAFT,
            'currency' => \App\Core\Markets\MarketCurrency::ofCompany((int) $companyId), // CU : the Market's currency (companies.currency does not exist)
            'idempotency_key' => $idempotencyKey,
        ]);

        app(AuditLogger::class)->logCompany(
            companyId: $companyId,
            action: 'payroll_run.created',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'description' => "PayrollRun created for {$start->format('Y-m-d')} to {$end->format('Y-m-d')}",
                ],
            ],
        );

        return $run;
    }
}
