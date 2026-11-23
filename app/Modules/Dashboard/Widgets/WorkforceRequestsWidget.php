<?php

namespace App\Modules\Dashboard\Widgets;

use App\Modules\Dashboard\Contracts\WidgetLayoutDefaults;
use App\Modules\Dashboard\Contracts\WidgetManifest;

/**
 * ADR-869 — cockpit « À valider »: the count of the user's OWN inbox (/workforce/requests, already scoped by decision
 * right + perimeter — never a company-wide counter), refreshed live. Client resolution, KPI family.
 * Catalog gate = workforce.leave_approve (the widget catalog requires ALL listed permissions; the inbox itself also
 * covers timesheets/swaps/amendments for those who hold the matching rights).
 */
class WorkforceRequestsWidget implements WidgetManifest
{
    use WidgetLayoutDefaults;

    public function key(): string { return 'workforce.requests'; }
    public function module(): string { return 'workforce'; }
    public function layout(): array { return ['default_w' => 3, 'default_h' => 2, 'min_w' => 3, 'max_w' => 6, 'min_h' => 2, 'max_h' => 2]; }
    public function category(): string { return 'workforce'; }
    public function component(): string { return 'WorkforceRequests'; }
    public function tags(): array { return ['workforce', 'kpi', 'pending', 'approvals']; }
    public function labelKey(): string { return 'requests.widget.label'; }
    public function descriptionKey(): string { return 'requests.widget.description'; }
    public function audience(): string { return 'company'; }
    public function scope(): string { return 'company'; }
    public function resolution(): string { return 'client'; }
    public function permissions(): array { return ['workforce.leave_approve']; }
    public function capabilities(): array { return []; }
    public function defaultConfig(): array { return []; }
    public function resolve(array $context): array { return []; }
    public function archetypes(): ?array { return ['management', 'operations_center']; }
}
