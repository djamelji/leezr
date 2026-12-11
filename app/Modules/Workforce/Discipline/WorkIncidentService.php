<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Absences\AbsenceJustificationService;
use App\Modules\Workforce\Documents\QuarantinedUpload;
use App\Modules\Workforce\Documents\QuarantineRefused;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.79 (D4) — the professional incident cycle : declared (manager in his perimeter, or HR) → the employee is told
 * at once and may answer (observations, pieces) → a reviewer QUALIFIES it (established / no action, motivated) or cancels
 * it (wrong). Established → a fact of the registry. Nothing automatic : no sanction, no effect on pay or contract.
 */
final class WorkIncidentService
{
    public const REVIEW_PERMISSION = 'workforce_incidents.review';

    public function __construct(private DisciplineFactRegistry $registry) {}

    /** @param  array{employee_id: int, category: string, occurred_on: string, known_on: string, title: string, description: string, employee_summary: string, witnesses?: ?array}  $data */
    public function declare(Company $company, User $actor, array $data, array $documents = []): WorkIncident
    {
        $occurred = CarbonImmutable::parse($data['occurred_on'])->toDateString();
        $known = CarbonImmutable::parse($data['known_on'])->toDateString();
        if ($known < $occurred) {
            throw ValidationException::withMessages(['known_on' => __('discipline.errors.known_before_facts')]);
        }
        $stored = $this->scan($documents, 'employer', (int) $company->id);

        try {
            $i = DB::transaction(function () use ($company, $actor, $data, $occurred, $known, $stored) {
                $i = WorkIncident::create(['company_id' => $company->id, 'employee_id' => (int) $data['employee_id'], 'category' => $data['category'],
                    'occurred_on' => $occurred, 'known_on' => $known, 'title' => trim($data['title']), 'description' => trim($data['description']),
                    'employee_summary' => trim($data['employee_summary']), 'witnesses' => array_values(array_filter(array_map('trim', (array) ($data['witnesses'] ?? [])))) ?: null,
                    'status' => WorkIncident::STATUS_DECLARED, 'declared_by_user_id' => $actor->id, 'lock_version' => 0]);
                foreach ($stored as $doc) {
                    $this->attach($i, $doc, $actor->id);
                }
                WorkIncidentEvent::record($i, 'declared', 'declarer', $actor->id, ['category' => $i->category, 'documents' => count($stored)]);

                return $i;
            });
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }
        DB::afterCommit(function () use ($company, $i) {
            $this->tellEmployee($company, $i, 'workforce.work_incident_declared');
            $this->tellReviewers($company, $i, 'workforce.work_incident_to_review', 'declared');
        });

        return $i;
    }

    /** The employee answers : observations (text) and optional pieces — before or after the qualification, always kept. */
    public function observe(WorkIncident $i, User $employeeUser, string $text, array $documents = []): WorkIncident
    {
        if (trim($text) === '') {
            throw ValidationException::withMessages(['text' => __('discipline.errors.observation_required')]);
        }
        if ($i->status === WorkIncident::STATUS_CANCELLED) {
            throw new \DomainException(__('discipline.errors.incident_cancelled'));
        }
        $stored = $this->scan($documents, 'employee', (int) $i->company_id);
        try {
            DB::transaction(function () use ($i, $employeeUser, $text, $stored) {
                foreach ($stored as $doc) {
                    $this->attach($i, $doc, $employeeUser->id, 'employee');
                }
                WorkIncidentEvent::record($i, 'observation', 'employee', $employeeUser->id, ['text' => trim($text), 'documents' => count($stored)]);
            });
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }
        $company = Company::find($i->company_id);
        DB::afterCommit(fn () => $company && $this->tellReviewers($company, $i, 'workforce.work_incident_observation', 'observation:'.now()->timestamp));

        return $i;
    }

    /** A reviewer qualifies : established (a fact of the registry) or no action (classed) — motivated, the observations read. */
    public function qualify(WorkIncident $i, User $actor, string $outcome, string $reason, ?int $expectedVersion = null): WorkIncident
    {
        if (! in_array($outcome, [WorkIncident::STATUS_ESTABLISHED, WorkIncident::STATUS_NO_ACTION], true)) {
            throw ValidationException::withMessages(['outcome' => __('discipline.errors.bad_outcome')]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($i, $actor, $outcome, $reason, $expectedVersion) {
            $i = WorkIncident::query()->lockForUpdate()->findOrFail($i->id);
            $this->assertVersion($i, $expectedVersion);
            if ($i->status !== WorkIncident::STATUS_DECLARED) {
                throw new \DomainException(__('discipline.errors.already_qualified'));
            }
            $observations = WorkIncidentEvent::query()->where('incident_id', $i->id)->where('event', 'observation')->count();
            $i->forceFill(['status' => $outcome, 'qualified_by_user_id' => $actor->id, 'qualified_at' => now(), 'qualification_reason' => trim($reason),
                'lock_version' => $i->lock_version + 1])->save();
            WorkIncidentEvent::record($i, 'qualified', 'reviewer', $actor->id, ['outcome' => $outcome, 'reason' => trim($reason), 'observations_seen' => $observations]);
            $this->registry->fromWorkIncident($i, $actor->id);
            $company = Company::find($i->company_id);
            DB::afterCommit(fn () => $company && $this->tellEmployee($company, $i, 'workforce.work_incident_qualified'));

            return $i;
        });
    }

    /** A wrong declaration is cancelled (motivated) : its registry fact, if any, becomes invalidated — never erased. */
    public function cancel(WorkIncident $i, User $actor, string $reason, ?int $expectedVersion = null): WorkIncident
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($i, $actor, $reason, $expectedVersion) {
            $i = WorkIncident::query()->lockForUpdate()->findOrFail($i->id);
            $this->assertVersion($i, $expectedVersion);
            if ($i->status === WorkIncident::STATUS_CANCELLED) {
                return $i;
            }
            $from = $i->status;
            $i->forceFill(['status' => WorkIncident::STATUS_CANCELLED, 'lock_version' => $i->lock_version + 1])->save();
            WorkIncidentEvent::record($i, 'cancelled', 'reviewer', $actor->id, ['from' => $from, 'reason' => trim($reason)]);
            $this->registry->fromWorkIncident($i, $actor->id);

            return $i;
        });
    }

    /** Members who may examine and qualify (owner included). */
    public function reviewers(Company $company): Collection
    {
        return $company->memberships()->with('user')->get()->pluck('user')->filter()
            ->filter(fn (User $u) => $u->hasCompanyPermission($company, self::REVIEW_PERMISSION))->values();
    }

    /** @return list<array{path: string, name: string, mime: ?string, size: int, engine: ?string, side: string, communicable: bool}> */
    private function scan(array $documents, string $side, int $companyId): array
    {
        $documents = array_values(array_filter($documents, fn ($d) => ($d['file'] ?? null) instanceof UploadedFile));
        if ($documents === []) {
            return [];
        }
        if (! AbsenceJustificationService::available()) { // no antivirus : refused, said
            throw ValidationException::withMessages(['documents' => __('absences.justification_unavailable')]);
        }
        $stored = [];
        try {
            foreach ($documents as $d) {
                $stored[] = app(QuarantinedUpload::class)->store($d['file'], 'work-incidents/'.$companyId, $companyId, \App\Core\Storage\StoragePurpose::LegallyDue, 'discipline') + ['side' => $side, 'communicable' => $side === 'employee' || ! empty($d['communicable'])];
            }
        } catch (QuarantineRefused $e) {
            $this->forget($stored);
            throw ValidationException::withMessages(['documents' => __($e->reason === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed')]);
        }

        return $stored;
    }

    private function attach(WorkIncident $i, array $doc, int $userId, ?string $side = null): void
    {
        WorkIncidentDocument::create(['company_id' => $i->company_id, 'incident_id' => $i->id, 'side' => $side ?? $doc['side'], 'communicable' => $doc['communicable'],
            'path' => $doc['path'], 'name' => $doc['name'], 'mime' => $doc['mime'], 'size' => $doc['size'], 'scan_engine' => $doc['engine'], 'uploaded_by_user_id' => $userId]);
    }

    private function forget(array $stored): void
    {
        foreach ($stored as $doc) { // a failed recording never leaves an orphan file
            app(\App\Core\Storage\TenantStorage::class)->release('local', $doc['path']);
        }
    }

    private function assertVersion(WorkIncident $i, ?int $expected): void
    {
        if ($expected !== null && $expected !== (int) $i->lock_version) {
            throw new \DomainException(__('discipline.errors.stale'));
        }
    }

    private function tellEmployee(Company $company, WorkIncident $i, string $topic): void
    {
        try {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($i->employee_id);
            $user = $employee?->user_id ? User::find($employee->user_id) : null;
            if ($user) {
                NotificationDispatcher::send($topic, collect([$user]), ['date' => $i->occurred_on->locale($user->locale ?: 'fr')->isoFormat('D MMM YYYY'),
                    'link' => '/company/workforce/me'], $company, null, "work_incident:{$i->id}:{$topic}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function tellReviewers(Company $company, WorkIncident $i, string $topic, string $stage): void
    {
        try {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($i->employee_id);
            $to = $this->reviewers($company)->reject(fn (User $u) => $employee && $employee->user_id === $u->id); // never about oneself
            foreach ($to as $user) {
                NotificationDispatcher::send($topic, collect([$user]), ['name' => $employee ? trim($employee->first_name.' '.$employee->last_name) : '',
                    'date' => $i->occurred_on->locale($user->locale ?: 'fr')->isoFormat('D MMM YYYY'), 'link' => '/company/people/'.$i->employee_id],
                    $company, null, "work_incident:{$i->id}:{$stage}:{$user->id}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
