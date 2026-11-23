<?php

namespace App\Modules\Workforce\Communications;

use App\Core\Audit\AuditLogger;
use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Announcement;
use App\Core\Workforce\AnnouncementReceipt;
use App\Core\Workforce\Employee;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * ADR-873 — communication centre (doc 11): ordinary communication only. Publication notifies the audience in-app and
 * live; when an acknowledgement is requested, « J'ai lu » stores a TECHNICAL read receipt (« Accusé technique du … »),
 * never called certified or registered. The qualified trust-service level (eIDAS registered e-mail) stays unavailable
 * until a legal check per Market and a qualified provider exist.
 */
final class AnnouncementService
{
    public function publish(Company $company, User $author, array $d): Announcement
    {
        if (trim((string) ($d['title'] ?? '')) === '' || trim((string) ($d['body'] ?? '')) === '') {
            throw ValidationException::withMessages(['title' => __('communications.required')]);
        }
        $a = Announcement::query()->create(['company_id' => $company->id, 'title' => trim($d['title']), 'body' => trim($d['body']), 'audience' => $d['audience'] ?? 'all',
            'audience_id' => $d['audience_id'] ?? null, 'ack_required' => (bool) ($d['ack_required'] ?? false), 'status' => 'published', 'created_by' => $author->id, 'published_at' => now()]);
        $users = $this->audience($a)->pluck('user_id')->filter()->unique()->values();
        try {
            NotificationDispatcher::send('workforce.announcement', User::query()->whereIn('id', $users)->get(), ['title' => $a->title, 'link' => '/company/workforce/me'], $company, null, 'announcement:'.$a->id);
        } catch (\Throwable $e) {
            report($e);
        }
        LiveEvents::record($company->id, 'announcement.published', 'announcement', $a->id, null, ['users' => $users->all()], []);
        app(AuditLogger::class)->logCompany($company->id, 'workforce.announcement.published', 'announcement', (string) $a->id, ['diffAfter' => ['audience' => $a->audience, 'recipients' => $users->count(), 'ack_required' => $a->ack_required]]);

        return $a;
    }

    /** Employees targeted (active), by department or position when specified. */
    public function audience(Announcement $a): Collection
    {
        $q = Employee::query()->where('company_id', $a->company_id)->where('status', 'active');
        if ($a->audience === 'department') {
            $q->where('department_id', $a->audience_id);
        } elseif ($a->audience === 'job_role') {
            $q->where('job_role_id', $a->audience_id);
        }

        return $q->get(['id', 'user_id', 'department_id', 'job_role_id']);
    }

    public function forEmployee(Employee $me): Collection
    {
        return Announcement::query()->where('company_id', $me->company_id)->where('status', 'published')
            ->where(fn ($q) => $q->where('audience', 'all')
                ->orWhere(fn ($w) => $w->where('audience', 'department')->where('audience_id', $me->department_id))
                ->orWhere(fn ($w) => $w->where('audience', 'job_role')->where('audience_id', $me->job_role_id)))
            ->orderByDesc('published_at')->limit(20)->get();
    }

    public function acknowledge(Employee $me, Announcement $a): AnnouncementReceipt
    {
        if (! $this->forEmployee($me)->contains('id', $a->id)) {
            abort(404);
        }

        return AnnouncementReceipt::query()->firstOrCreate(['announcement_id' => $a->id, 'employee_id' => $me->id], ['company_id' => $me->company_id, 'read_at' => now()]);
    }
}
