<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\CollectiveWidget;
use App\Modules\Dashboard\Contracts\WidgetManifest;
use Illuminate\Support\Carbon;


/** ADR-744 (P1) — widget workforce.hours_trend (server-resolved, données réelles, gated workforce.timesheet_view). */
class WorkforceHoursTrendWidget implements WidgetManifest, CollectiveWidget
{
    use WidgetLayoutDefaults;

    public function key(): string { return 'workforce.hours_trend'; }
    public function module(): string { return 'workforce'; }
    public function layout(): array { return ['default_w' => 8, 'default_h' => 4, 'min_w' => 3, 'max_w' => 12, 'min_h' => 2, 'max_h' => 6]; } // ADR-856 — family size profile
    public function category(): string { return 'workforce'; }
    public function component(): string { return 'WorkforceHoursTrend'; }
    public function tags(): array { return ['workforce', 'workforce', 'kpi']; }
    public function labelKey(): string { return 'workforce.widgets.WorkforceHoursTrend'; }
    public function descriptionKey(): string { return 'workforce.widgets.WorkforceHoursTrendDesc'; }
    public function audience(): string { return 'company'; }
    public function scope(): string { return 'company'; }
    public function resolution(): string { return 'server'; }
    public function permissions(): array
    {
        return []; // ADR-816 : a personal right is not a prerequisite ; authority = collectiveDomain()
    }
    public function capabilities(): array { return []; }
    public function defaultConfig(): array { return []; }
    public function archetypes(): ?array { return ['management','operations_center']; }

    public function resolve(array $context): array
    {
        $cid = (int) ($context['company_id'] ?? 0);
        try {
            $labels = []; $hours = [];
            $today = Carbon::now(\App\Core\Workforce\ShiftTime::companyZone($cid)); // ADR-956 : the company's last 7 days
            for ($i = 6; $i >= 0; $i--) {
                $d = $today->copy()->subDays($i);
                $min = (int) \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $cid)->whereDate('date', $d->toDateString())->sum('total_worked_minutes');
                $labels[] = ucfirst($d->locale(app()->getLocale())->isoFormat('dd'));
                $hours[] = round($min / 60, 1);
            }
            return ['labels' => $labels, 'hours' => $hours];
        } catch (\Throwable $e) {
            return ['error' => true];
        }
    }

    /** ADR-816 — company-wide aggregate : requires the « see all » authority of this domain. */
    public function collectiveDomain(): string
    {
        return 'time';
    }
}
