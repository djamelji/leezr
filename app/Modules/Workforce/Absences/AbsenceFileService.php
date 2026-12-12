<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Notifications\NotificationDispatcher;
use App\Core\System\SchemaGate;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Counting\CountingRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Finalisation 2 (ADR-908) — the FILE of an absence, with three INDEPENDENT dimensions never mixed :
 *  - nature : the Company's absence type (its category) ;
 *  - authorization : requested | authorized | unauthorized | to_review ;
 *  - justification : not_required | optional | expected | submitted | accepted | refused | late.
 * The type's policy is the default (Company), a Market floor can never be weakened, a manager may ask an extra document
 * (reason, traced) but never lifts an obligation. An absence is recorded at once, document or not ; a missed deadline
 * makes the justification LATE — never an unjustified absence (that is a decision). Documents : fail-closed antivirus,
 * served only to the person and to HR (`leave_manage`), never to a manager ; notifications never name a health reason.
 */
final class AbsenceFileService
{
    public const POLICIES = ['none' => 0, 'optional' => 1, 'required' => 2];

    // ADR-962.70 — the categories and the stoppage natures live in AbsenceCategory (the single definition)

    public static function boot(): void
    {
        LeaveRequest::created(function (LeaveRequest $l) {
            if (SchemaGate::ready('absences') && $l->authorization_status === null) {
                app(self::class)->open($l, auth()->user());
            }
        });
        LeaveRequest::updated(function (LeaveRequest $l) {
            if (! SchemaGate::ready('absences') || ! $l->wasChanged('status')) {
                return;
            }
            $auth = match ($l->status) {
                LeaveRequest::STATUS_APPROVED => in_array($l->authorization_status, ['unauthorized', 'to_review'], true) ? $l->authorization_status : 'authorized',
                LeaveRequest::STATUS_REJECTED => 'unauthorized',
                default => $l->authorization_status,
            };
            if ($auth !== $l->authorization_status) {
                LeaveRequest::withoutEvents(fn () => $l->forceFill(['authorization_status' => $auth])->saveQuietly());
                app(self::class)->event($l, 'authorization_'.$auth, auth()->user(), 'system', ['from_status' => $l->getOriginal('status')]);
            }
        });
    }

    /** The EFFECTIVE policy of a type : the Company's, never below the Market floor for its category. */
    /**
     * ADR-963 addendum 3 — a justification is exempt from the storage quota only when this absence's policy REQUIRES
     * one (the employer asks for it) ; an optional justification is a voluntary deposit, blockable like any other.
     */
    public function storagePurpose(LeaveRequest $l): \App\Core\Storage\StoragePurpose
    {
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->leave_type_id)->first();

        return $type && $this->policy($type)['justification'] === 'required'
            ? \App\Core\Storage\StoragePurpose::Requested : \App\Core\Storage\StoragePurpose::Optional;
    }

    public function policy(LeaveType $t, ?Company $company = null): array
    {
        $company ??= Company::withoutGlobalScopes()->where('id', $t->company_id)->first();
        $floor = $company && $t->category ? CountingRules::read($company, null, now()->toDateString(), 'absence_category_floor') : ['usable' => false, 'value' => null, 'status' => 'missing'];
        $min = $floor['usable'] ? ($floor['value'][$t->category]['justification'] ?? 'none') : 'none';
        $own = $t->justification_policy ?? 'none';
        $policy = self::POLICIES[$own] >= (self::POLICIES[$min] ?? 0) ? $own : $min;
        $minDelay = $floor['usable'] ? ($floor['value'][$t->category]['delay_hours'] ?? null) : null;

        return [
            'category' => $t->category ?? ($t->consumesBalance() ? 'paid_leave' : 'other'),
            'durations' => $t->durations ?: ['full', 'partial', 'multi'],
            'counting_unit' => $t->counting_unit ?: ($t->consumesBalance() ? 'days' : 'hours'),
            'consumes_balance' => $t->consumesBalance(),
            'requires_approval' => (bool) $t->requires_approval,
            'justification' => $policy,
            'justification_floor' => $min !== 'none' ? $min : null,
            // the shortest delay wins (a Market delay can never be lengthened by the Company) ; none = no deadline
            'delay_hours' => collect([$t->justification_delay_hours, $minDelay])->filter(fn ($v) => $v !== null)->min(),
            'extendable' => (bool) $t->extendable,
            'declarable_by' => $t->declarable_by ?: ['employee', 'manager', 'hr'],
            'validated_by' => $t->validated_by ?: ['manager', 'hr'],
            'payroll_effect' => $t->payroll_effect ?: ($t->is_paid ? 'paid' : 'unpaid'),
            'archived' => $t->archived_at !== null,
            'floor_review' => $floor['status'],
        ];
    }

    /** A new absence : its authorization and justification from the type's effective policy (Company default). */
    public function open(LeaveRequest $l, ?User $actor): void
    {
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->leave_type_id)->first();
        if (! $type) {
            return;
        }
        $p = $this->policy($type);
        $own = $actor && (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $actor->id;
        $auth = $p['category'] === 'unauthorized' ? 'to_review'
            : ($l->status === LeaveRequest::STATUS_APPROVED || ! $p['requires_approval'] ? 'authorized' : 'requested');
        $just = ['required' => 'expected', 'optional' => 'optional', 'none' => 'not_required'][$p['justification']];
        $due = $just === 'expected' && $p['delay_hours'] ? CarbonImmutable::parse($l->created_at ?? now())->addHours($p['delay_hours']) : null;
        LeaveRequest::withoutEvents(fn () => $l->forceFill(['authorization_status' => $auth, 'justification_status' => $just, 'justification_due_at' => $due])->saveQuietly());
        $l->syncChanges(); // still a CREATION for the next listeners (live events / webhooks « leave.requested »), not an update
        $this->event($l, 'declared', $actor, $own ? 'employee' : ($actor ? 'manager' : 'system'), ['authorization' => $auth, 'justification' => $just, 'due' => $due?->toIso8601String()]);
        if ($just === 'expected') {
            $this->tellEmployee($l, 'workforce.absence_justification_expected');
        }
    }

    public function attach(LeaveRequest $l, UploadedFile $file, User $actor, string $kind = 'initial', ?string $comment = null): AbsenceDocument
    {
        if (! AbsenceJustificationService::available()) {
            throw new \DomainException(__('absences.justification_unavailable'));
        }
        $quarantine = Storage::disk('quarantine');
        $qPath = $quarantine->putFileAs('absences/'.$l->company_id, $file, Str::uuid()->toString().'.bin');
        $result = \App\Core\Documents\Scanning\FileScannerManager::driver()->scan($quarantine->path($qPath));
        if (! $result->isClean()) {
            $quarantine->delete($qPath);
            $this->event($l, 'document_refused_by_scan', $actor, null, ['verdict' => $result->verdict], false);
            throw new \DomainException(__($result->verdict === 'infected' ? 'absences.justification_infected' : 'absences.justification_scan_failed'));
        }
        // ADR-963 — counted ; never refused only when the absence's policy requires the justification
        try {
            $final = app(\App\Core\Storage\TenantStorage::class)->putFile(\App\Core\Models\Company::query()->findOrFail($l->company_id), 'local',
                'absences/'.$l->company_id.'/'.$l->id, $quarantine->path($qPath), 'absences', $this->storagePurpose($l), $file->extension() ?: 'bin')->path;
        } finally {
            $quarantine->delete($qPath);
        }

        return DB::transaction(function () use ($l, $file, $actor, $kind, $comment, $final, $result) {
            $doc = AbsenceDocument::withoutGlobalScopes()->create(['company_id' => $l->company_id, 'leave_request_id' => $l->id, 'employee_id' => $l->employee_id,
                'kind' => in_array($kind, ['initial', 'replacement', 'complement'], true) ? $kind : 'initial', 'path' => $final, 'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(), 'engine' => $result->engine, 'uploaded_by' => $actor->id, 'comment' => $comment ? mb_substr($comment, 0, 500) : null]);
            $meta = $l->metadata ?? [];
            $meta['justification'] = ['document_id' => $doc->id, 'name' => $doc->name, 'at' => now()->toIso8601String()]; // Lot 3 compatibility
            $late = $l->justification_due_at && now()->gt($l->justification_due_at);
            LeaveRequest::withoutEvents(fn () => $l->forceFill(['justification_status' => 'submitted', 'metadata' => $meta] + ($late && ! $l->justification_late_at ? ['justification_late_at' => now()] : []))->saveQuietly());
            $this->event($l, 'document_'.$doc->kind, $actor, $this->kind($l, $actor), ['document_id' => $doc->id, 'late' => $late, 'comment' => $comment]);
            $this->tellHr($l, 'workforce.absence_justification_received');

            return $doc;
        });
    }

    public function review(AbsenceDocument $doc, User $actor, bool $accept, ?string $reason): LeaveRequest
    {
        if (! $accept && mb_strlen(trim((string) $reason)) < 3) {
            throw new \DomainException(__('absences.reason_required'));
        }
        $l = LeaveRequest::withoutGlobalScopes()->where('company_id', $doc->company_id)->where('id', $doc->leave_request_id)->firstOrFail();
        $doc->forceFill(['review_status' => $accept ? 'accepted' : 'refused', 'review_reason' => $reason ? mb_substr($reason, 0, 500) : null, 'reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();
        LeaveRequest::withoutEvents(fn () => $l->forceFill(['justification_status' => $accept ? 'accepted' : 'refused'])->saveQuietly());
        $this->event($l, $accept ? 'document_accepted' : 'document_refused', $actor, 'hr', ['document_id' => $doc->id, 'reason' => $reason]);
        $this->tellEmployee($l, 'workforce.absence_justification_decided');

        return $l;
    }

    /** A manager asks an EXTRA document (reason, traced) ; it never removes an obligation, only adds one. */
    public function requestDocument(LeaveRequest $l, User $actor, string $reason, ?int $delayHours): LeaveRequest
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw new \DomainException(__('absences.reason_required'));
        }
        $due = $delayHours ? now()->addHours($delayHours) : $l->justification_due_at;
        LeaveRequest::withoutEvents(fn () => $l->forceFill(['justification_status' => 'expected', 'justification_due_at' => $due, 'justification_reminded_at' => null])->saveQuietly());
        $this->event($l, 'document_requested', $actor, 'manager', ['reason' => $reason, 'due' => $due?->toIso8601String()]);
        $this->tellEmployee($l, 'workforce.absence_justification_expected');

        return $l;
    }

    public function setAuthorization(LeaveRequest $l, User $actor, string $status, string $reason): LeaveRequest
    {
        if (! in_array($status, ['authorized', 'unauthorized', 'to_review'], true) || mb_strlen(trim($reason)) < 3) {
            throw new \DomainException(__('absences.reason_required'));
        }
        $before = $l->authorization_status;
        LeaveRequest::withoutEvents(fn () => $l->forceFill(['authorization_status' => $status])->saveQuietly());
        $this->event($l, 'authorization_'.$status, $actor, 'hr', ['from' => $before, 'reason' => $reason]);

        return $l;
    }

    /** An extension (prolongation) : a NEW absence of the same type from the next day, linked, with its own justification. */
    public function extend(LeaveRequest $l, User $actor, string $dateTo, string $reason, bool $byManager): LeaveRequest
    {
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->leave_type_id)->firstOrFail();
        if (! $this->policy($type)['extendable']) {
            throw new \DomainException(__('absences.not_extendable'));
        }
        $from = $l->date_to->copy()->addDay()->toDateString();
        if ($dateTo < $from) {
            throw new \DomainException(__('absences.bad_extension'));
        }
        $employee = Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->firstOrFail();
        // ADR-962.68 — an extension the person files for themself is a request : the Company's notice applies (a manager's is not)
        if (! $byManager && ($gap = LeaveNotice::gap($employee, (int) $l->leave_type_id, $from))) {
            throw new \DomainException(__('Ce type de congé se demande au moins :days jours à l\'avance : première date possible le :date.', [
                'days' => $gap['required'], 'date' => $gap['earliest']->locale('fr')->isoFormat('D MMMM YYYY')]));
        }

        return DB::transaction(function () use ($l, $actor, $dateTo, $reason, $byManager, $from, $employee) {
            $n = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $employee, leaveTypeId: $l->leave_type_id, dateFrom: $from, dateTo: $dateTo,
                daysCountHundredths: (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($dateTo)) + 1) * 100, reason: $reason);
            LeaveRequest::withoutEvents(fn () => $n->forceFill(['extends_leave_request_id' => $l->id])->saveQuietly());
            if ($byManager) {
                $n = app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $n->fresh(), reviewerId: $actor->id, reviewNote: $reason);
            }
            $this->event($l, 'extended', $actor, $byManager ? 'manager' : 'employee', ['extension_id' => $n->id, 'to' => $dateTo]);

            return $n->fresh();
        });
    }

    /**
     * « Arrêt de travail / AT-MP » (Market FR and any Market) : administrative follow-up only — dates, extension chain,
     * return, the accident's circumstances (never a diagnosis), the employer's formalities as a CHECKLIST whose deadlines
     * come from validated Market rules (none = « not determinable »). Nothing is transmitted to any body : no official
     * integration exists ; each formality is done outside Leezr and recorded here (date, reference).
     */
    public function updateStoppage(LeaveRequest $l, User $actor, array $d): LeaveRequest
    {
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->leave_type_id)->first();
        $category = $type ? $this->policy($type)['category'] : null;
        if (! AbsenceCategory::isStoppageValue($category)) {
            throw new \DomainException(__('absences.not_stoppage'));
        }
        $s = $l->stoppage ?? [];
        foreach (['return_date', 'accident_date', 'accident_time', 'accident_place', 'circumstances', 'witness', 'employer_informed_at'] as $k) {
            if (array_key_exists($k, $d)) {
                $s[$k] = $d[$k] === null ? null : mb_substr((string) $d[$k], 0, $k === 'circumstances' ? 1000 : 200);
            }
        }
        foreach ((array) ($d['formalities'] ?? []) as $key => $f) {
            if (in_array($key, self::formalities($category), true)) {
                $s['formalities'][$key] = ['status' => in_array($f['status'] ?? null, ['todo', 'done', 'not_applicable'], true) ? $f['status'] : 'todo',
                    'done_on' => $f['done_on'] ?? null, 'reference' => isset($f['reference']) ? mb_substr((string) $f['reference'], 0, 80) : null];
            }
        }
        LeaveRequest::withoutEvents(fn () => $l->forceFill(['stoppage' => $s])->saveQuietly());
        $this->event($l, 'stoppage_updated', $actor, 'hr', ['keys' => array_keys($d)], false);

        return $l;
    }

    public static function formalities(?string $category): array
    {
        return match ($category) {
            'work_accident', 'commute_accident' => ['accident_declaration', 'salary_certificate', 'dsn_event'],
            'sickness', 'occupational_disease' => ['salary_certificate', 'dsn_event'], // ADR-962.70 : a work stoppage (deadlines : Market data)
            default => [],
        };
    }

    /** Deadlines of the formalities : validated Market rules only (`stoppage_formality_delays` = {key: hours}). */
    public function formalityDeadlines(LeaveRequest $l, string $category): array
    {
        $company = Company::withoutGlobalScopes()->where('id', $l->company_id)->first();
        $r = CountingRules::read($company, null, now()->toDateString(), 'stoppage_formality_delays');
        $from = CarbonImmutable::parse($l->stoppage['employer_informed_at'] ?? $l->stoppage['accident_date'] ?? $l->date_from);

        return collect(self::formalities($category))->mapWithKeys(fn ($k) => [$k => $r['usable'] && is_numeric($r['value'][$k] ?? null)
            ? ['due' => $from->addHours((int) $r['value'][$k])->toIso8601String(), 'source' => 'market']
            : ['due' => null, 'source' => $r['status']]])->all();
    }

    /** Reminders before the deadline, LATE at the deadline (never unjustified), HR told ; idempotent, catches up after an outage. */
    /**
     * ADR-965.1 — $resumedAt : the module came back from an interruption. A deadline that passed while it was off sets its
     * REAL state (late) silently — no historical notification, still listed in the absence queue — and a reminder whose
     * time fell in the interruption is not sent after the fact. Original deadlines and dates are kept.
     */
    public function sweep(Company $company, CarbonImmutable $now, ?CarbonImmutable $resumedAt = null): array
    {
        $out = ['reminded' => 0, 'late' => 0];
        $open = LeaveRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('justification_status', 'expected')->whereNotNull('justification_due_at')->get();
        foreach ($open as $l) {
            $due = CarbonImmutable::parse($l->justification_due_at);
            $created = CarbonImmutable::parse($l->created_at);
            $remindAt = $created->addSeconds((int) ($created->diffInSeconds($due) * 0.75)); // product setting : at 3/4 of the delay
            $duringInterruption = $resumedAt !== null && $due->lt($resumedAt);
            if ($now->gte($due)) {
                LeaveRequest::withoutEvents(fn () => $l->forceFill(['justification_status' => 'late', 'justification_late_at' => $now])->saveQuietly());
                $this->event($l, 'justification_late', null, 'system', ['due' => $due->toIso8601String()] + ($duringInterruption ? ['during_module_interruption' => true, 'notified' => false] : []));
                if (! $duringInterruption) {
                    $this->tellEmployee($l, 'workforce.absence_justification_late');
                    $this->tellHr($l, 'workforce.absence_justification_late');
                }
                $out['late']++;
            } elseif ($resumedAt !== null && $remindAt->lt($resumedAt)) {
                // the reminder time fell in the interruption : not sent after the fact (the deadline itself still applies)
            } elseif ($now->gte($remindAt) && $l->justification_reminded_at === null) {
                LeaveRequest::withoutEvents(fn () => $l->forceFill(['justification_reminded_at' => $now])->saveQuietly());
                $this->event($l, 'justification_reminded', null, 'system', ['due' => $due->toIso8601String()]);
                $this->tellEmployee($l, 'workforce.absence_justification_reminder');
                $out['reminded']++;
            }
        }

        return $out;
    }

    public function event(LeaveRequest $l, string $event, ?User $actor, ?string $kind, array $payload = [], bool $visible = true): void
    {
        if (! SchemaGate::ready('absences')) {
            return;
        }
        AbsenceEvent::withoutGlobalScopes()->create(['company_id' => $l->company_id, 'leave_request_id' => $l->id, 'event' => $event, 'actor_id' => $actor?->id,
            'actor_kind' => $kind, 'payload' => $payload ?: null, 'visible_to_employee' => $visible, 'created_at' => now()]);
        app(AuditLogger::class)->logCompany((int) $l->company_id, 'workforce.absence_'.$event, 'leave_request', (string) $l->id, ['metadata' => $payload + ['category' => 'workforce.absences'], 'actorId' => $actor?->id]);
    }

    /** May this user read the CONTENT of the documents ? the person, or HR (`leave_manage`) — never a manager as such. */
    public static function canReadDocuments(Company $company, User $user, LeaveRequest $l): bool
    {
        return (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $user->id
            || $user->hasCompanyPermission($company, 'workforce.leave_manage');
    }

    private function kind(LeaveRequest $l, User $actor): string
    {
        return (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $actor->id ? 'employee' : 'hr';
    }

    /** Notifications never name the nature (no health information) : « an absence of <date> ». */
    private function tellEmployee(LeaveRequest $l, string $topic): void
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->first();
        $u = $e?->user_id ? User::query()->find($e->user_id) : null;
        $company = Company::withoutGlobalScopes()->where('id', $l->company_id)->first();
        if ($u && $company) {
            DB::afterCommit(fn () => NotificationDispatcher::send($topic, collect([$u]), $this->params($l, $e, $u) + ['link' => '/company/workforce/me?section=absences'], $company, null, "absence:{$l->id}:{$topic}:".($l->justification_due_at?->timestamp ?? 0)));
        }
    }

    private function tellHr(LeaveRequest $l, string $topic): void
    {
        $company = Company::withoutGlobalScopes()->where('id', $l->company_id)->first();
        $e = Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->first();
        if (! $company || ! $e) {
            return;
        }
        $hr = $company->memberships()->with('user')->get()->pluck('user')->filter()->filter(fn (User $u) => $u->hasCompanyPermission($company, 'workforce.leave_manage'))->values();
        foreach ($hr as $u) {
            DB::afterCommit(fn () => NotificationDispatcher::send($topic, collect([$u]), $this->params($l, $e, $u) + ['link' => '/company/workforce/leave/files?file='.$l->id] /* ADR-912 U0 (UX-08) : the file itself, in the queue */, $company, null, "absence:{$l->id}:{$topic}:{$u->id}"));
        }
    }

    private function params(LeaveRequest $l, Employee $e, User $u): array
    {
        $loc = $u->locale ?: 'fr';

        return ['name' => trim($e->first_name.' '.$e->last_name), 'date' => $l->date_from?->locale($loc)->isoFormat('D MMM YYYY'),
            'due' => $l->justification_due_at ? CarbonImmutable::parse($l->justification_due_at)->locale($loc)->isoFormat('D MMM YYYY HH:mm') : '—'];
    }
}
