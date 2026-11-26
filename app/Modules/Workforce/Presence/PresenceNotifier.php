<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * ADR-903 — who is told what, and when (each at most once, timestamps on the incident). In-app channel only (the
 * topics' default) : no external channel is pretended.
 *
 *  - the EMPLOYEE : a reminder « you were expected at 09:00 » once the reminder delay is reached (if the policy allows) ;
 *  - the MANAGER (direct manager's account, else the people who see everyone's time) : the first alert once the alert
 *    delay is reached, again when the shift ends without punch (presumed absence), and for a forgotten clock-out or a
 *    presence during an approved absence ;
 *  - ESCALATION to the people who see everyone's time when nobody acted after the escalation delay.
 * Late arrivals, early departures and work outside planning are never pushed : they wait in the requests inbox.
 */
final class PresenceNotifier
{
    public function thresholds(PresenceIncident $i, array $emp, CarbonImmutable $now): int
    {
        $rules = $emp['rules'];
        $start = $i->expected_at ? CarbonImmutable::instance($i->expected_at) : null;
        $sent = 0;
        $company = Company::query()->find($i->company_id);
        $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->find($i->employee_id);
        if (! $company || ! $employee) {
            return 0;
        }
        $params = fn (?User $u) => $this->params($i, $employee, $u);

        if ($i->type === 'not_arrived' && $rules['employee_reminder_enabled'] && $i->employee_reminded_at === null && $start
            && $now->gte($start->addMinutes($rules['employee_reminder_after_minutes']))) {
            $user = $employee->user_id ? User::find($employee->user_id) : null;
            if ($user) {
                NotificationDispatcher::send('workforce.presence_reminder', collect([$user]), $params($user) + ['link' => '/company/workforce/me'], $company, null, "presence:{$i->id}:reminder");
                $sent++;
            }
            $this->mark($i, 'employee_reminded_at', 'employee_reminded', $now, ['user' => $user?->id]);
        }

        $alertDue = match ($i->type) {
            'not_arrived' => $start && $now->gte($start->addMinutes($rules['manager_alert_after_minutes'])),
            'presumed_absence', 'missing_clock_out', 'leave_presence_conflict' => true,
            default => false,
        };
        $justAlerted = false;
        if ($alertDue && $i->manager_alerted_at === null) {
            $justAlerted = true;
            $to = $this->managers($company, $employee);
            $this->send($company, 'workforce.presence_incident', $to, $i, $employee, 'alert');
            $sent += $to->count();
            $this->mark($i, 'manager_alerted_at', 'manager_alerted', $now, ['users' => $to->pluck('id')->values()->all()]);
        }
        if ($i->type === 'presumed_absence' && $i->absence_alerted_at === null) {
            if (! $justAlerted && $i->manager_alerted_at !== null) { // alerted earlier while « not arrived » : say it is now an absence
                $to = $this->managers($company, $employee);
                $this->send($company, 'workforce.presence_incident', $to, $i, $employee, 'absence');
                $sent += $to->count();
            }
            $this->mark($i, 'absence_alerted_at', 'absence_alerted', $now);
        }

        if (in_array($i->type, ['not_arrived', 'presumed_absence'], true) && $i->status === PresenceIncident::STATUS_DETECTED && $i->escalated_at === null
            && $start && $now->gte($start->addMinutes($rules['escalation_after_minutes']))) {
            $already = collect($this->managers($company, $employee))->pluck('id')->all();
            $to = $this->hr($company)->reject(fn (User $u) => in_array($u->id, $already, true))->values();
            $this->send($company, 'workforce.presence_escalated', $to, $i, $employee, 'escalation');
            $sent += $to->count();
            $this->mark($i, 'escalated_at', 'escalated', $now, ['users' => $to->pluck('id')->values()->all()]);
        }

        return $sent;
    }

    public static function canDecide(Company $company, User $user): bool
    {
        return $user->hasCompanyPermission($company, 'workforce.time_manage') || $user->hasCompanyPermission($company, 'workforce.timesheet_approve_team')
            || $user->hasCompanyPermission($company, 'workforce.presence_qualify'); // aligned with WorkforceAccess::canQualifyPresence
    }

    /** Direct manager's account if any (still a member, and allowed to decide), else the people who see everyone's time. */
    public function managers(Company $company, Employee $employee): Collection
    {
        if ($employee->manager_id) {
            $mgr = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($employee->manager_id);
            $user = $mgr?->user_id ? User::find($mgr->user_id) : null;
            // only a manager who CAN act on it (decide for his team, or everyone's time) ; else the HR people are told
            $member = $user && $company->memberships()->where('user_id', $user->id)->exists();
            if ($member && self::canDecide($company, $user)) {
                return collect([$user]);
            }
            // Finalisation (ADR-908) — a direct manager who cannot decide is still INFORMED (he sees his team) ; the people
            // who can decide receive it too, so the incident is always actionable. Was : the direct manager never knew.
            if ($member && $user->hasCompanyPermission($company, 'workforce.view')) {
                return $this->hr($company)->push($user)->unique('id')->values();
            }
        }

        return $this->hr($company);
    }

    /** Members who may DECIDE for everyone (time_manage, owner included) — never someone who could only read. */
    public function hr(Company $company): Collection
    {
        return $company->memberships()->with('user')->get()->pluck('user')->filter()
            ->filter(fn (User $u) => $u->hasCompanyPermission($company, 'workforce.time_manage'))->values();
    }

    private function send(Company $company, string $topic, Collection $to, PresenceIncident $i, Employee $employee, string $stage): void
    {
        foreach ($to as $user) {
            NotificationDispatcher::send($topic, collect([$user]), $this->params($i, $employee, $user) + ['link' => '/company/workforce/requests'], $company, null, "presence:{$i->id}:{$stage}:{$user->id}");
        }
    }

    private function mark(PresenceIncident $i, string $column, string $event, CarbonImmutable $now, array $payload = []): void
    {
        $i->forceFill([$column => $now])->save();
        PresenceIncidentEvent::record($i, $event, 'system', null, $payload);
    }

    private function params(PresenceIncident $i, Employee $employee, ?User $user): array
    {
        $loc = $user?->locale ?: 'fr';

        return [
            'name' => trim($employee->first_name.' '.$employee->last_name),
            'what' => __('presence.type.'.$i->type, [], $loc),
            'date' => $i->local_date?->locale($loc)->isoFormat('D MMM YYYY'),
            'start' => $i->expected_start?->format('H:i') ?? '',
            'minutes' => (string) ($i->minutes ?? ''),
        ];
    }
}
