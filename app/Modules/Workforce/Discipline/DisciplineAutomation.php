<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Presence\PresenceIncident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.84 (D6) — repeated facts open a PREPARATORY case, never more. The count is a projection of the registry
 * (never a mutable counter) ; the case is opened by the same capacity as a manual one (atomic reservation) ; the
 * managers are told ; nothing is convoked, decided, pronounced nor notified to the employee. Off by default.
 */
class DisciplineAutomation
{
    public const OPEN_PERMISSION = 'workforce_discipline.open';

    public const WARNING = 'written_warning';

    public function __construct(private readonly DisciplineCaseService $cases) {}

    /** @return list<string> the natures a rule may watch */
    public static function natures(): array
    {
        return array_merge(array_map(fn ($t) => "presence.{$t}.unjustified", PresenceIncident::TYPES), array_map(fn ($c) => "work_incident.{$c}", WorkIncident::CATEGORIES));
    }

    /** Evaluate after a registry change, once committed ; never breaks the action that triggered it. */
    public static function afterChange(int $companyId, int $employeeId): void
    {
        DB::afterCommit(function () use ($companyId, $employeeId) {
            try {
                $company = Company::find($companyId);
                if ($company) {
                    app(self::class)->evaluate($company, $employeeId);
                }
            } catch (\Throwable $e) {
                Log::warning('[discipline] automation evaluation failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
            }
        });
    }

    public static function enabled(Company $company): bool
    {
        return DisciplineFactRegistry::active((int) $company->id)
            && (bool) DisciplineSettings::query()->where('company_id', $company->id)->value('automation_enabled');
    }

    /**
     * Rules in a deterministic order (oldest first), employees by id, facts by date then id : each fact is reserved once ;
     * a conflicting reservation creates nothing (re-evaluated next pass). Resumable : a second pass finds nothing new.
     *
     * @return list<DisciplineCase>
     */
    public function evaluate(Company $company, ?int $employeeId = null, ?string $today = null): array
    {
        if (! self::enabled($company) || DisciplineSanctions::scale($company) === []) { // no validated catalogue confirmed : nothing
            return [];
        }
        $today ??= now()->toDateString();
        $opened = [];
        foreach ($this->rules($company, $today) as $rule) {
            foreach ($this->groups($company, $rule, $today, $employeeId) as $emp => $sets) {
                foreach ($sets as $facts) { // distinct sets of facts : distinct preparatory cases, never merged
                    if ($c = $this->open($company, $rule, (int) $emp, $facts)) {
                        $opened[] = $c;
                    }
                }
            }
        }

        return $opened;
    }

    /** Informative : how many employees would reach the threshold today — nothing is opened. */
    public function preview(Company $company, array $natures, int $threshold, int $windowDays, string $effectiveFrom, ?string $today = null): array
    {
        $rule = new DisciplineRule(['natures' => $natures, 'threshold' => $threshold, 'window_days' => $windowDays, 'effective_from' => $effectiveFrom]);
        $groups = $this->groups($company, $rule, $today ?? now()->toDateString(), null);

        return ['employees' => count($groups), 'cases' => array_sum(array_map('count', $groups)), 'regulatory_available' => DisciplineSanctions::scale($company) !== []];
    }

    /** @return Collection<int, DisciplineRule> */
    private function rules(Company $company, string $today): Collection
    {
        return DisciplineRule::query()->where('company_id', $company->id)->where('active', true)->whereDate('effective_from', '<=', $today)->orderBy('id')->get();
    }

    /** @return array<int, list<list<int>>> employee id → consecutive full sets of `threshold` counting facts, oldest first */
    private function groups(Company $company, DisciplineRule $rule, string $today, ?int $employeeId): array
    {
        $from = max(CarbonImmutable::parse($today)->subDays((int) $rule->window_days - 1)->toDateString(), CarbonImmutable::parse($rule->effective_from)->toDateString());
        $facts = DisciplineFact::query()->where('company_id', $company->id)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereIn('nature', (array) $rule->natures)
            ->where('state', DisciplineFact::STATE_ELIGIBLE)->whereNull('procedure_id')
            ->where(fn ($q) => $q->whereNull('state_reason')->orWhere('state_reason', '!=', 'case_abandoned')) // never re-triggered after an abandon
            ->whereNotIn('contest_status', ['open', 'upheld'])
            ->whereNotNull('known_on_confirmed_at')
            ->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $today)
            ->orderBy('employee_id')->orderBy('occurred_on')->orderBy('id')->get()
            ->filter(fn (DisciplineFact $f) => DisciplineFactRegistry::sourceValid($f) && DisciplineFactRegistry::regulatory($f, $company->market_key, $today)['status'] === 'within');

        return $facts->groupBy('employee_id')->filter(fn ($g) => $g->count() >= (int) $rule->threshold)
            ->map(fn ($g) => $g->values()->chunk((int) $rule->threshold)->filter(fn ($set) => $set->count() === (int) $rule->threshold)
                ->map(fn ($set) => $set->pluck('id')->map(fn ($id) => (int) $id)->values()->all())->values()->all())->all();
    }

    private function open(Company $company, DisciplineRule $rule, int $employeeId, array $factIds): ?DisciplineCase
    {
        $draft = (bool) DisciplineSettings::query()->where('company_id', $company->id)->value('automation_draft_warning')
            && collect(DisciplineSanctions::scale($company))->contains('code', self::WARNING);
        try {
            $c = $this->cases->open($company, $employeeId, $factIds, $draft ? 'simplified' : 'interview', $draft ? self::WARNING : null,
                __('discipline.automation.summary', ['n' => count($factIds), 'days' => (int) $rule->window_days]), null,
                ['origin' => 'automatic', 'auto_rule_id' => (int) $rule->id, 'auto_rule_version' => (int) $rule->version]);
        } catch (\DomainException|ValidationException) {
            return null; // taken by a concurrent case, or no longer openable : re-evaluated at the next pass
        }
        DisciplineCaseEvent::record($c, 'auto_opened', null, ['rule_id' => (int) $rule->id, 'rule_version' => (int) $rule->version, 'facts' => $factIds, 'draft_warning' => $draft]);
        $employeeUserId = Employee::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($employeeId)->value('user_id');
        $managers = $company->memberships()->with('user')->get()->pluck('user')->filter()
            ->filter(fn ($u) => (int) $u->id !== (int) $employeeUserId && $u->hasCompanyPermission($company, self::OPEN_PERMISSION))->values();
        if ($managers->isNotEmpty()) {
            NotificationDispatcher::send('workforce.discipline_case_auto_opened', $managers, ['link' => '/company/workforce/discipline/cases'], $company, null, "discipline_case:{$c->id}:auto_opened");
        }

        return $c;
    }
}
