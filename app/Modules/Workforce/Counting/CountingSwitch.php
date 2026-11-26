<?php

namespace App\Modules\Workforce\Counting;

use App\Core\Audit\AuditLogger;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimesheetLine;
use Carbon\CarbonImmutable;

/**
 * C4 (ADR-908 Lot 5) — the CONTROLLED switch of a Company to the new counting : never global, never retroactive on a
 * locked period, only after a comparative simulation (old / new) run in the last 30 days, at a date ≥ today. Stored as
 * a dated Company policy (`workforce / counting_engine`) ; the history is the policy rows + the audit.
 */
final class CountingSwitch
{
    public const KEY = 'counting_engine';

    public static function modeAt(int $companyId, string $date): string
    {
        $p = CompanyPolicy::withoutGlobalScopes()->where('company_id', $companyId)->domain('workforce')->forKey(self::KEY)->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))->orderByDesc('effective_from')->first();

        return ($p?->value['engine'] ?? 'legacy') === 'c4' ? 'c4' : 'legacy';
    }

    public static function state(int $companyId): array
    {
        $rows = CompanyPolicy::withoutGlobalScopes()->where('company_id', $companyId)->domain('workforce')->forKey(self::KEY)->orderBy('effective_from')->get();
        $last = self::lastSimulation($companyId);

        return ['mode_today' => self::modeAt($companyId, now()->toDateString()),
            'history' => $rows->map(fn ($p) => ['engine' => $p->value['engine'] ?? 'legacy', 'from' => $p->effective_from?->toDateString()])->values(),
            'last_simulation' => $last ? ['at' => $last->created_at?->toIso8601String(), 'from' => $last->metadata['from'] ?? null, 'to' => $last->metadata['to'] ?? null] : null];
    }

    /** Old (inherited daily threshold, ADR-701) versus new (C4) for every salaried person of the period — read only. */
    public function simulate(int $companyId, string $from, string $to, ?array $visibleIds = null): array
    {
        $engine = app(TimeCountingEngine::class);
        $rows = [];
        $people = Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereNotIn('status', ['terminated'])
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('id', $visibleIds))->orderBy('last_name')->get();
        foreach ($people as $e) {
            if (! $e->isSalaried()) {
                continue;
            }
            $lines = TimesheetLine::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $e->id)->whereBetween('date', [$from, $to])->get();
            if ($lines->isEmpty()) {
                continue;
            }
            $old = (int) $lines->sum('daily_overtime_minutes');
            $new = $engine->forPeriod($e, $from, $to);
            $rows[] = ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name), 'regime' => $new['regime'],
                'old_overtime_minutes' => $old, 'new_overtime_minutes' => $new['totals']['overtime_minutes'], 'new_complementary_minutes' => $new['totals']['complementary_minutes'],
                'difference_minutes' => $new['totals']['overtime_minutes'] + $new['totals']['complementary_minutes'] - $old,
                'status' => $new['status'], 'reasons' => $new['reasons'], 'overtime_by_rate' => $new['totals']['overtime_by_rate']];
        }
        $summary = ['people' => count($rows), 'computed' => count(array_filter($rows, fn ($r) => $r['status'] === 'computed')),
            'unverifiable' => count(array_filter($rows, fn ($r) => in_array($r['status'], ['unverifiable', 'partial'], true))),
            'differences' => count(array_filter($rows, fn ($r) => $r['difference_minutes'] !== 0))];
        app(AuditLogger::class)->logCompany($companyId, 'workforce.counting_simulated', 'counting', 'simulation', ['metadata' => ['from' => $from, 'to' => $to] + $summary]);

        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'summary' => $summary, 'state' => self::state($companyId)];
    }

    public function switchTo(int $companyId, string $engine, string $from, string $reason): array
    {
        $day = CarbonImmutable::parse($from)->toDateString();
        if ($day < now()->toDateString()) {
            throw new \DomainException(__('counting.no_past'));
        }
        if ($engine === 'c4' && ! self::lastSimulation($companyId, 30)) {
            throw new \DomainException(__('counting.simulation_required'));
        }
        CompanyPolicy::withoutGlobalScopes()->where('company_id', $companyId)->domain('workforce')->forKey(self::KEY)->whereNull('effective_until')
            ->whereDate('effective_from', '<', $day)->update(['effective_until' => CarbonImmutable::parse($day)->subDay()->toDateString()]);
        CompanyPolicy::withoutGlobalScopes()->where('company_id', $companyId)->domain('workforce')->forKey(self::KEY)->whereDate('effective_from', '>=', $day)->delete(); // a not-yet-effective switch is replaced
        CompanyPolicy::withoutGlobalScopes()->create(['company_id' => $companyId, 'domain' => 'workforce', 'policy_key' => self::KEY, 'value' => ['engine' => $engine],
            'effective_from' => $day, 'source' => 'admin_manual', 'metadata' => ['reason' => $reason]]);
        app(AuditLogger::class)->logCompany($companyId, 'workforce.counting_switched', 'counting', $engine, ['metadata' => ['from' => $day, 'reason' => $reason]]);

        return self::state($companyId);
    }

    private static function lastSimulation(int $companyId, ?int $withinDays = null)
    {
        return \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('action', 'workforce.counting_simulated')
            ->when($withinDays, fn ($q) => $q->where('created_at', '>=', now()->subDays($withinDays)))->orderByDesc('id')->first();
    }
}
