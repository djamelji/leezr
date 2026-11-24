<?php

namespace App\Modules\Workforce\Presence;

use Carbon\CarbonImmutable;

/** ADR-905 — approval refused : the timesheet was generated before regularisations of these days (stale hours). */
class TimesheetOutdated extends \DomainException
{
    public function __construct(public readonly array $days)
    {
        parent::__construct(__('presence.timesheet_outdated', ['list' => implode(', ', array_map(fn ($d) => CarbonImmutable::parse($d)->locale(app()->getLocale())->isoFormat('D MMM'), $days))]));
    }

    public function toPayload(): array
    {
        return ['message' => $this->getMessage(), 'code' => 'timesheet_outdated', 'days' => $this->days];
    }
}
