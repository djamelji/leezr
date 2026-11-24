<?php

namespace Tests\Support;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Presence\PresenceRules;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;

/** P0 présence — a FR company with Workforce, an owner and helpers (employee with contract, published shift, punch). */
trait BuildsPresenceCompany
{
    use ActivatesCompanyModules, SetsUpCompanyRbac;

    protected Company $co;

    protected User $owner;

    protected function presenceCompany(string $market = 'FR', string $tz = 'Europe/Paris'): Company
    {
        PresenceRules::flush();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::updateOrCreate(['key' => $market], ['name' => $market, 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => $tz, 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => strtolower($market), 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        $this->seed(\Database\Seeders\NotificationTopicSeeder::class);
        \Illuminate\Support\Facades\Notification::fake();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        $this->co = Company::create(['name' => 'P0 '.uniqid(), 'slug' => 'p0-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => $market]);
        $this->activateCompanyModules($this->co);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->co);
        $this->owner = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        return $this->co;
    }

    protected function presenceEmployee(string $first, ?int $managerId = null, bool $contract = true, ?User $user = null): Employee
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $first, 'last_name' => 'P0', 'email' => uniqid().'@co.test', 'status' => 'active',
            'hire_date' => '2026-01-01', 'manager_id' => $managerId, 'user_id' => $user?->id]);
        if ($contract) {
            app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0));
        }

        return $e;
    }

    /** Published shift, wall clock of $tz. */
    protected function presenceShift(Employee $e, string $date, string $from, string $to, string $tz = 'Europe/Paris', ?string $endDate = null): Shift
    {
        $s = app(CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $e->id, date: $date, startAt: "$date $from:00", endAt: ($endDate ?? $date)." $to:00", timezone: $tz, skipOverstaffing: true);
        app(PublishShiftsUseCase::class)->execute($this->co->id, [$s->id]);

        return $s->fresh();
    }

    /** Punch with UTC instants ($out null = still open). */
    protected function presencePunch(Employee $e, string $date, string $inUtc, ?string $outUtc = null): TimeEntry
    {
        return TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $date, 'clock_in' => $inUtc, 'clock_out' => $outUtc,
            'status' => $outUtc ? TimeEntry::STATUS_COMPLETED : TimeEntry::STATUS_WORKING, 'source' => 'web',
            'total_worked_minutes' => $outUtc ? (int) \Carbon\Carbon::parse($inUtc)->diffInMinutes(\Carbon\Carbon::parse($outUtc)) : 0]);
    }
}
