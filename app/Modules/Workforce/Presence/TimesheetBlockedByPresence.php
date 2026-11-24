<?php

namespace App\Modules\Workforce\Presence;

use Illuminate\Support\Collection;

/** ADR-905 — approval refused : the days to qualify, with the incidents to open (shown by the timesheet screen). */
class TimesheetBlockedByPresence extends \DomainException
{
    public function __construct(public readonly Collection $incidents)
    {
        parent::__construct(PresenceTimesheetGuard::message($incidents));
    }

    public function toPayload(): array
    {
        return ['message' => $this->getMessage(), 'code' => 'presence_to_qualify',
            'incidents' => $this->incidents->map(fn ($i) => ['id' => $i->id, 'date' => $i->local_date->toDateString(), 'type' => $i->type, 'status' => $i->status])->values()->all()];
    }

}

