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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.82 (D5b1) — from a prepared case to a notified sanction, humans only :
 *  - a decision PROJECT (measure, motivated decision), versioned ; with the four-eyes option a distinct authorised
 *    person approves THAT version (any change voids it) ;
 *  - the checks before pronouncing, on VALIDATED rules only (a missing indispensable check blocks, said), frozen into
 *    the sanction ; facts sanctioned at pronouncement ; never twice ;
 *  - the notification (mode admitted by the catalogue, date, the notified letter scanned and immutable, optional proof
 *    of sending), then the receipt ; on the simplified path, pronounced and notified together ;
 *  - the antecedents (earlier sanctions, invocable from the validated rule ; otherwise « not certified »).
 * Nothing on pay, time or contract ; no postal integration.
 */
final class DisciplineDecisionService
{
    use StoresDisciplineDocuments;

    public function draft(DisciplineCase $case, Company $company, string $code, string $text, int $actorId, ?int $expected = null): DisciplineCase
    {
        if (trim($text) === '') {
            throw ValidationException::withMessages(['decision_text' => __('discipline.errors.reason_required')]);
        }
        $entry = $this->measure($company, $code, $case->path);

        return $this->onCase($case, $expected, function (DisciplineCase $c) use ($entry, $text, $actorId) {
            if ($c->path === 'interview' && ! $c->interview_held_on) {
                throw new \DomainException(__('discipline.errors.interview_not_held'));
            }
            $c->forceFill(['decision_sanction' => $entry['code'], 'decision_text' => trim($text), 'decision_version' => $c->decision_version + 1,
                'decided_by' => $actorId, 'decided_at' => now(), 'approved_by' => null, 'approved_at' => null, 'approved_version' => null])->save(); // a change voids the approval
            DisciplineCaseEvent::record($c, 'decision_drafted', $actorId, ['sanction' => $entry['code'], 'version' => $c->decision_version]);
        });
    }

    public function approve(DisciplineCase $case, Company $company, int $actorId, int $decisionVersion): DisciplineCase
    {
        return $this->onCase($case, null, function (DisciplineCase $c) use ($company, $actorId, $decisionVersion) {
            if (! $this->fourEyes($company)) {
                throw new \DomainException(__('discipline.errors.no_four_eyes'));
            }
            if (! $c->decision_sanction || (int) $c->decision_version !== $decisionVersion) {
                throw new \DomainException(__('discipline.errors.decision_changed'));
            }
            if ((int) $c->decided_by === $actorId) {
                throw new \DomainException(__('discipline.errors.same_validator'));
            }
            $c->forceFill(['approved_by' => $actorId, 'approved_at' => now(), 'approved_version' => $decisionVersion])->save();
            DisciplineCaseEvent::record($c, 'decision_approved', $actorId, ['version' => $decisionVersion]);
        });
    }

    /**
     * What blocks pronouncing on that date (empty : nothing), and the regulatory versions it would use.
     *
     * @return array{blocking: list<string>, regulatory: array<string, mixed>}
     */
    public function readiness(DisciplineCase $c, Company $company, string $pronouncedOn): array
    {
        $blocking = [];
        $reg = ['catalog_version_id' => null, 'prescription' => [], 'delays_version_id' => null];
        $catalog = DisciplineSanctions::catalog($company->market_key, $pronouncedOn);
        $entry = $catalog ? collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->decision_sanction) : null;
        $reg['catalog_version_id'] = $catalog['version_id'] ?? null;
        match (true) {
            ! $catalog => $blocking[] = 'catalog_unavailable',
            ! $c->decision_sanction => $blocking[] = 'no_decision',
            ! $entry || ! $entry['supported'] => $blocking[] = 'measure_not_supported',
            $c->path === 'simplified' && $entry['interview'] !== 'optional' => $blocking[] = 'interview_required',
            default => null,
        };
        if ($c->decision_sanction && $this->fourEyes($company) && ((int) $c->approved_version !== (int) $c->decision_version || ! $c->approved_by)) {
            $blocking[] = 'approval_missing';
        }
        if ($c->path === 'interview' && ! $c->interview_held_on) {
            $blocking[] = 'interview_not_held';
        }
        // the facts : still held by this case (minus the ones removed, motivated), no open contestation, their source unchanged
        $facts = DisciplineFact::query()->where('procedure_id', $c->id)->get();
        $held = DisciplineCaseEvent::query()->where('case_id', $c->id)->where('event', 'opened')->value('payload')['facts'] ?? [];
        $removed = DisciplineCaseEvent::query()->where('case_id', $c->id)->where('event', 'fact_removed')->get()->map(fn ($e) => (int) ($e->payload['fact_id'] ?? 0))->all();
        $held = array_values(array_diff(array_map('intval', $held), $removed));
        if ($facts->count() !== count($held) || $facts->contains(fn ($f) => $f->state !== DisciplineFact::STATE_RESERVED || in_array($f->contest_status, ['open', 'upheld'], true))) {
            $blocking[] = 'facts_to_treat';
        } elseif ($facts->contains(fn ($f) => ! DisciplineFactRegistry::sourceValid($f))) {
            $blocking[] = 'source_changed';
        }
        // prescription at the legally relevant date : the convocation (interview path) or the pronouncement (simplified)
        $relevant = $c->path === 'interview' ? ($c->convocation_sent_on?->toDateString() ?? $pronouncedOn) : $pronouncedOn;
        foreach ($facts as $f) {
            $r = DisciplineFactRegistry::regulatory($f, $company->market_key, $relevant);
            $reg['prescription'][$f->id] = $r + ['at' => $relevant];
            if ($r['status'] === 'unavailable') {
                $blocking[] = 'prescription_unavailable';
            } elseif ($r['status'] === 'past_deadline') {
                $blocking[] = 'time_barred';
            }
        }
        // the delays after the interview : the interview path only
        if ($c->path === 'interview' && $c->interview_on) {
            $rule = DisciplineProcedureDelays::rule($company->market_key, $pronouncedOn);
            $reg['delays_version_id'] = $rule['version_id'] ?? null;
            if (! $rule) {
                $blocking[] = 'delays_unavailable';
            } else {
                $earliest = DisciplineProcedureDelays::earliest($c->interview_on->toDateString(), (int) $rule['value']['pronounce_min_after_interview']['value'], (string) $company->market_key);
                $latest = DisciplineProcedureDelays::add($c->interview_on->toDateString(), $rule['value']['pronounce_max_after_interview']);
                $reg += ['earliest' => $earliest, 'latest' => $latest];
                // ADR-962.83 (review) — the validated delay between convocation and interview (null = no numeric minimum)
                $min = $rule['value']['interview_after_convocation'] ?? null;
                if ($min && $c->convocation_sent_on && $c->interview_on->toDateString() < DisciplineProcedureDelays::add($c->convocation_sent_on->toDateString(), $min)) {
                    $blocking[] = 'interview_too_soon';
                }
                if ($earliest === null) {
                    $blocking[] = 'calendar_unavailable';
                } elseif ($pronouncedOn < $earliest) {
                    $blocking[] = 'too_early';
                } elseif ($pronouncedOn > $latest) {
                    $blocking[] = 'too_late';
                }
            }
        }
        if ($c->status !== DisciplineCase::STATUS_DRAFT) {
            $blocking[] = 'not_open';
        }

        return ['blocking' => array_values(array_unique($blocking)), 'regulatory' => $reg];
    }

    /**
     * @param  array{mode: string, sent_on: string, letter: UploadedFile, send_proof?: ?UploadedFile}|null  $notification  the simplified path : together
     */
    public function pronounce(DisciplineCase $case, Company $company, string $pronouncedOn, int $actorId, ?array $notification = null): DisciplineSanction
    {
        $pronouncedOn = CarbonImmutable::parse($pronouncedOn)->toDateString();
        if ($notification) {
            $notification['sent_on'] = CarbonImmutable::parse($notification['sent_on'])->toDateString();
        }
        $stored = $notification ? $this->scan(array_filter(['letter' => $notification['letter'] ?? null, 'send_proof' => $notification['send_proof'] ?? null]), (int) $company->id) : [];
        try {
            $sanction = DB::transaction(function () use ($case, $company, $pronouncedOn, $actorId, $notification, $stored) {
                $c = DisciplineCase::query()->lockForUpdate()->findOrFail($case->id);
                // the facts are locked BEFORE the checks : a contestation cannot slip between the check and the sanction
                DisciplineFact::query()->where('procedure_id', $c->id)->lockForUpdate()->get();
                if (DisciplineSanction::query()->where('case_id', $c->id)->exists()) {
                    throw new \DomainException(__('discipline.errors.already_pronounced'));
                }
                $ready = $this->readiness($c, $company, $pronouncedOn);
                if ($ready['blocking']) {
                    throw ValidationException::withMessages(['pronounced_on' => array_map(fn ($b) => __('discipline.blocking.'.$b), $ready['blocking'])]);
                }
                $entry = collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->decision_sanction);
                $s = DisciplineSanction::create(['company_id' => $c->company_id, 'employee_id' => $c->employee_id, 'case_id' => $c->id, 'code' => $entry['code'],
                    'label' => $entry['label'], 'decision_text' => $c->decision_text, 'pronounced_on' => $pronouncedOn, 'pronounced_by' => $actorId,
                    'regulatory' => $ready['regulatory'], 'status' => DisciplineSanction::STATUS_PRONOUNCED]);
                // the facts are protected from a second sanction at once — never waiting for the delivery
                foreach (DisciplineFact::query()->where('procedure_id', $c->id)->lockForUpdate()->get() as $f) {
                    $f->forceFill(['state' => DisciplineFact::STATE_SANCTIONED, 'sanction_id' => $s->id, 'state_reason' => 'sanction_pronounced', 'state_changed_at' => now(),
                        'state_changed_by' => $actorId, 'lock_version' => $f->lock_version + 1])->save();
                    DisciplineFactEvent::record($f, 'state_changed', $actorId, ['from' => DisciplineFact::STATE_RESERVED, 'to' => DisciplineFact::STATE_SANCTIONED, 'sanction_id' => $s->id]);
                }
                $c->forceFill(['status' => DisciplineCase::STATUS_PRONOUNCED, 'lock_version' => $c->lock_version + 1])->save();
                DisciplineCaseEvent::record($c, 'pronounced', $actorId, ['sanction' => $s->code, 'on' => $pronouncedOn]);
                if ($notification) {
                    $this->recordNotification($c, $s, $company, $notification['mode'], $notification['sent_on'], $stored, $actorId, $notification['prepared_letter_id'] ?? null);
                }

                return $s;
            });
        } catch (\Throwable $e) {
            $this->forget($stored); // a failed recording never leaves an orphan file

            throw $e;
        }
        if ($notification) {
            DB::afterCommit(fn () => $this->tellEmployee($company, $case, 'workforce.discipline_sanction_notified'));
        }

        return $sanction;
    }

    /** @param  array{letter: UploadedFile, send_proof?: ?UploadedFile}  $files */
    public function notify(DisciplineSanction $sanction, Company $company, string $mode, string $sentOn, array $files, int $actorId, ?int $preparedId = null): DisciplineSanction
    {
        $sentOn = CarbonImmutable::parse($sentOn)->toDateString();
        $stored = $this->scan(array_filter($files), (int) $company->id);
        try {
            $s = DB::transaction(function () use ($sanction, $company, $mode, $sentOn, $stored, $actorId, $preparedId) {
                $s = DisciplineSanction::query()->lockForUpdate()->findOrFail($sanction->id);
                $c = DisciplineCase::query()->findOrFail($s->case_id);
                $this->recordNotification($c, $s, $company, $mode, $sentOn, $stored, $actorId, $preparedId);

                return $s->fresh();
            });
        } catch (\Throwable $e) {
            $this->forget($stored);

            throw $e;
        }
        DB::afterCommit(fn () => $this->tellEmployee($company, DisciplineCase::query()->findOrFail($s->case_id), 'workforce.discipline_sanction_notified'));

        return $s;
    }

    public function receipt(DisciplineSanction $sanction, string $receivedOn, ?UploadedFile $proof, int $actorId): DisciplineSanction
    {
        $receivedOn = CarbonImmutable::parse($receivedOn)->toDateString();
        $stored = $proof ? $this->scan(['receipt_proof' => $proof], (int) $sanction->company_id) : [];
        try {
            return DB::transaction(function () use ($sanction, $receivedOn, $stored, $actorId) {
                $s = DisciplineSanction::query()->lockForUpdate()->findOrFail($sanction->id);
                if ($s->status !== DisciplineSanction::STATUS_NOTIFIED) {
                    throw new \DomainException(__('discipline.errors.not_notified'));
                }
                if ($s->received_on) {
                    throw new \DomainException(__('discipline.errors.already_received'));
                }
                if ($receivedOn < $s->notified_on->toDateString()) {
                    throw ValidationException::withMessages(['received_on' => __('discipline.errors.received_before_sent')]);
                }
                $c = DisciplineCase::query()->findOrFail($s->case_id);
                $this->attach($c, $stored, $actorId);
                $s->forceFill(['received_on' => $receivedOn, 'lock_version' => $s->lock_version + 1])->save();
                DisciplineCaseEvent::record($c, 'received', $actorId, ['on' => $receivedOn]);

                return $s;
            });
        } catch (\Throwable $e) {
            $this->forget($stored);

            throw $e;
        }
    }

    /**
     * Earlier sanctions of the employee (never cancelled ones), with their invocability at the relevant date from the
     * validated rule — or null : « not certified ».
     *
     * @return list<array<string, mixed>>
     */
    public static function antecedents(Company $company, int $employeeId, ?int $exceptCaseId, string $at): array
    {
        $rule = DisciplineProcedureDelays::rule($company->market_key, $at);

        return DisciplineSanction::query()->where('company_id', $company->id)->where('employee_id', $employeeId)
            ->where('status', '!=', DisciplineSanction::STATUS_CANCELLED)->when($exceptCaseId, fn ($q) => $q->where('case_id', '!=', $exceptCaseId))
            ->orderByDesc('pronounced_on')->limit(50)->get()
            ->map(fn (DisciplineSanction $s) => ['id' => $s->id, 'label' => $s->label, 'pronounced_on' => $s->pronounced_on->toDateString(), 'status' => $s->status,
                'invocable' => $rule ? DisciplineProcedureDelays::add($s->pronounced_on->toDateString(), $rule['value']['antecedent_invocable']) >= $at : null])
            ->values()->all();
    }

    private function recordNotification(DisciplineCase $c, DisciplineSanction $s, Company $company, string $mode, string $sentOn, array $stored, int $actorId, ?int $preparedId = null): void
    {
        if ($s->status !== DisciplineSanction::STATUS_PRONOUNCED) {
            throw new \DomainException(__('discipline.errors.already_notified'));
        }
        $entry = collect(DisciplineSanctions::catalog($company->market_key)['sanctions'] ?? [])->firstWhere('code', $s->code);
        if (! $entry || ! in_array($mode, $entry['notification_modes'], true)) {
            throw ValidationException::withMessages(['mode' => __('discipline.errors.mode_not_admitted')]);
        }
        if ($sentOn < $s->pronounced_on->toDateString() || $sentOn > now()->toDateString()) {
            throw ValidationException::withMessages(['sent_on' => __('discipline.errors.sent_out_of_range')]);
        }
        if (($s->regulatory['latest'] ?? null) && $sentOn > $s->regulatory['latest']) {
            throw ValidationException::withMessages(['sent_on' => __('discipline.blocking.too_late')]);
        }
        if (! collect($stored)->contains('kind', 'letter') && ! $preparedId) {
            throw ValidationException::withMessages(['letter' => __('discipline.errors.letter_required')]);
        }
        if ($preparedId && ! collect($stored)->contains('kind', 'letter')) { // ADR-962.83 : the letter prepared for THIS decision version becomes the notified one
            DisciplineLetterService::useAs($c, $preparedId, 'sanction', 'letter', $actorId);
        }
        $this->attach($c, $stored, $actorId);
        $s->forceFill(['status' => DisciplineSanction::STATUS_NOTIFIED, 'notification_mode' => $mode, 'notified_on' => $sentOn, 'notified_by' => $actorId,
            'lock_version' => $s->lock_version + 1])->save();
        DisciplineCaseEvent::record($c, 'notified', $actorId, ['mode' => $mode, 'on' => $sentOn]);
    }

    /** @return array{code: string, interview: string, supported: bool, label: string} */
    private function measure(Company $company, string $code, string $path): array
    {
        $entry = collect(DisciplineSanctions::scale($company))->firstWhere('code', $code);
        if (! $entry) {
            throw ValidationException::withMessages(['sanction' => __('discipline.errors.sanction_not_in_scale')]);
        }
        if (! $entry['supported']) {
            throw ValidationException::withMessages(['sanction' => __('discipline.blocking.measure_not_supported')]);
        }
        if ($path === 'simplified' && $entry['interview'] !== 'optional') {
            throw ValidationException::withMessages(['sanction' => __('discipline.errors.interview_required')]);
        }

        return $entry;
    }

    private function fourEyes(Company $company): bool
    {
        return (bool) DisciplineSettings::query()->where('company_id', $company->id)->value('four_eyes');
    }

    private function onCase(DisciplineCase $case, ?int $expected, callable $fn): DisciplineCase
    {
        return DB::transaction(function () use ($case, $expected, $fn) {
            $c = DisciplineCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($c->status !== DisciplineCase::STATUS_DRAFT) {
                throw new \DomainException(__('discipline.errors.case_closed'));
            }
            if ($expected !== null && $expected !== (int) $c->lock_version) {
                throw new \DomainException(__('discipline.errors.case_stale'));
            }
            $fn($c);
            $c->forceFill(['lock_version' => $c->lock_version + 1])->save();

            return $c;
        });
    }

    public function tellEmployee(Company $company, DisciplineCase $c, string $topic): void
    {
        try {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($c->employee_id);
            $user = $employee?->user_id ? User::find($employee->user_id) : null;
            if ($user) {
                NotificationDispatcher::send($topic, collect([$user]), ['link' => '/company/my-space/today'], $company, null, "discipline_case:{$c->id}:{$topic}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
