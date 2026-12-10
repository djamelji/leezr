<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Modules\Workforce\Presence\PresenceIncident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.79 (D4) — THE disciplinary facts registry (ADR-962.78 rev. 3). A projection of established source facts :
 *  - a presence incident qualified unjustified (late, early, absence) → an eligible fact ; a fact that vanished
 *    (punch corrected, shift cancelled) → invalidated ;
 *  - a professional incident established → an eligible fact ; cancelled (wrong) → invalidated.
 * Fed only by qualifications made from now on : nothing historical becomes eligible (no backfill). Never erased, never a
 * counter : what is « not counted » is what is reserved / sanctioned / time-barred / invalidated / dismissed.
 * D4 handles eligible → invalidated | dismissed ; reserved and sanctioned are D5's (procedures, sanctions).
 */
final class DisciplineFactRegistry
{
    public const UNJUSTIFIED = ['unjustified', 'unjustified_absence'];

    /** A presence incident was decided, or its fact vanished : project it. */
    public function fromPresenceIncident(PresenceIncident $i, ?int $actorId = null): ?DisciplineFact
    {
        $established = $i->fact_active && in_array($i->qualification, self::UNJUSTIFIED, true) && $i->status === PresenceIncident::STATUS_CONFIRMED;
        $fact = $this->find((int) $i->company_id, DisciplineFact::SOURCE_PRESENCE, (int) $i->id);
        if ($established && ! $fact && self::active((int) $i->company_id)) {
            return $this->create((int) $i->company_id, (int) $i->employee_id, DisciplineFact::SOURCE_PRESENCE, (int) $i->id,
                'presence.'.$i->type.'.unjustified', $i->local_date->toDateString(),
                // an automatic detection : the employer knows the day it is detected (traced, correctable)
                CarbonImmutable::parse($i->detected_at ?? $i->local_date)->toDateString(), 'detection', $actorId);
        }
        if (! $established && $fact) {
            return $this->transition($fact, DisciplineFact::STATE_INVALIDATED, $i->fact_active ? 'source_requalified' : 'source_fact_vanished', $actorId);
        }

        return $fact;
    }

    /** A professional incident was qualified or cancelled : project it. */
    public function fromWorkIncident(WorkIncident $w, ?int $actorId = null): ?DisciplineFact
    {
        $fact = $this->find((int) $w->company_id, DisciplineFact::SOURCE_WORK, (int) $w->id);
        if ($w->status === WorkIncident::STATUS_ESTABLISHED && ! $fact && self::active((int) $w->company_id)) {
            return $this->create((int) $w->company_id, (int) $w->employee_id, DisciplineFact::SOURCE_WORK, (int) $w->id,
                'work_incident.'.$w->category, $w->occurred_on->toDateString(), $w->known_on->toDateString(), 'declared', $actorId);
        }
        if ($w->status === WorkIncident::STATUS_CANCELLED && $fact) {
            return $this->transition($fact, DisciplineFact::STATE_INVALIDATED, 'source_cancelled', $actorId);
        }

        return $fact;
    }

    /** A reviewer decides not to pursue a real fact (motivated, traced). */
    public function dismiss(DisciplineFact $f, int $actorId, string $reason): DisciplineFact
    {
        return $this->transition($f, DisciplineFact::STATE_DISMISSED, trim($reason), $actorId, requireReason: true);
    }

    /** The date the employer learnt of the facts, corrected : traced (from, to, reason) ; never silently. */
    public function correctKnownOn(DisciplineFact $f, string $date, string $reason, int $actorId): DisciplineFact
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($f, $date, $reason, $actorId) {
            $f = DisciplineFact::query()->lockForUpdate()->findOrFail($f->id);
            $from = $f->known_on->toDateString();
            $to = CarbonImmutable::parse($date)->toDateString();
            if ($to < $f->occurred_on->toDateString()) {
                throw ValidationException::withMessages(['known_on' => __('discipline.errors.known_before_facts')]);
            }
            $f->forceFill(['known_on' => $to, 'known_on_origin' => 'corrected', 'lock_version' => $f->lock_version + 1])->save();
            DisciplineFactEvent::record($f, 'known_on_corrected', $actorId, ['from' => $from, 'to' => $to, 'reason' => trim($reason)]);

            return $f;
        });
    }

    /** The employee contests a fact : an independent dimension, the fact keeps its state and its links. */
    public function contest(DisciplineFact $f, int $userId, string $reason): DisciplineFact
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($f, $userId, $reason) {
            $f = DisciplineFact::query()->lockForUpdate()->findOrFail($f->id);
            if ($f->contest_status === 'open') {
                throw new \DomainException(__('discipline.errors.contest_open'));
            }
            $f->forceFill(['contest_status' => 'open', 'contested_at' => now(), 'contested_by' => $userId, 'contest_reason' => trim($reason),
                'contest_resolution' => null, 'contest_resolved_at' => null, 'contest_resolved_by' => null, 'lock_version' => $f->lock_version + 1])->save();
            DisciplineFactEvent::record($f, 'contested', $userId, ['reason' => trim($reason)]);

            return $f;
        });
    }

    /** A reviewer resolves a contestation : upheld → an eligible fact is invalidated ; rejected → unchanged. Motivated. */
    public function resolveContest(DisciplineFact $f, int $actorId, bool $upheld, string $resolution): DisciplineFact
    {
        if (trim($resolution) === '') {
            throw ValidationException::withMessages(['resolution' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($f, $actorId, $upheld, $resolution) {
            $f = DisciplineFact::query()->lockForUpdate()->findOrFail($f->id);
            if ($f->contest_status !== 'open') {
                throw new \DomainException(__('discipline.errors.no_open_contest'));
            }
            $f->forceFill(['contest_status' => $upheld ? 'upheld' : 'rejected', 'contest_resolution' => trim($resolution), 'contest_resolved_at' => now(),
                'contest_resolved_by' => $actorId, 'lock_version' => $f->lock_version + 1])->save();
            DisciplineFactEvent::record($f, 'contest_resolved', $actorId, ['upheld' => $upheld, 'resolution' => trim($resolution)]);
            if ($upheld && $f->state === DisciplineFact::STATE_ELIGIBLE) {
                $f = $this->transition($f, DisciplineFact::STATE_INVALIDATED, 'contest_upheld', $actorId);
            }

            return $f;
        });
    }

    /**
     * The regulatory reading of a fact (prescription on known_on) : from the VALIDATED Market rule only, counted in
     * calendar units (never a fixed number of days). Without a validated rule : « unavailable », said, never guessed.
     *
     * @return array{status: string, deadline?: string, rule_version_id?: int}
     */
    public static function regulatory(DisciplineFact $f, ?string $marketKey, ?string $today = null): array
    {
        $m = $marketKey ? MarketRuleSet::applicable($marketKey, 'workforce', 'discipline_prescription', $today ?? now()->toDateString()) : null;
        $value = $m && $m->effectiveReviewStatus() === 'validated' ? (array) $m->value : null;
        $n = (int) ($value['value'] ?? 0);
        $unit = $value['unit'] ?? null;
        if (! $value || $n <= 0 || ! in_array($unit, ['day', 'month', 'year'], true)) {
            return ['status' => 'unavailable'];
        }
        $known = CarbonImmutable::parse($f->known_on);
        $deadline = match ($unit) { 'day' => $known->addDays($n), 'month' => $known->addMonthsNoOverflow($n), 'year' => $known->addYearsNoOverflow($n) };

        return ['status' => ($today ?? now()->toDateString()) > $deadline->toDateString() ? 'past_deadline' : 'within', 'deadline' => $deadline->toDateString(), 'rule_version_id' => (int) $m->id];
    }

    /**
     * ADR-962.80 — the registry is fed only while the Discipline module is active : a fact established while it was not
     * never becomes eligible later (no retroactivity) ; existing facts keep their history (and may still be invalidated).
     */
    public static function active(int $companyId): bool
    {
        $company = Company::find($companyId);

        return $company && \App\Core\Modules\ModuleGate::isActive($company, 'workforce_discipline');
    }

    public static function marketKeyOf(int $companyId): ?string
    {
        return Company::find($companyId)?->market_key; // the tenant root itself : no scope bypass (ADR-733.2)
    }

    private function find(int $companyId, string $type, int $id): ?DisciplineFact
    {
        return DisciplineFact::query()->where('company_id', $companyId)->where('source_type', $type)->where('source_id', $id)->first();
    }

    private function create(int $companyId, int $employeeId, string $type, int $id, string $nature, string $occurred, string $known, string $origin, ?int $actorId): DisciplineFact
    {
        // unique (company, source) : a concurrent projection never duplicates — the second one reads the first
        $inserted = DB::table('workforce_discipline_facts')->insertOrIgnore(['company_id' => $companyId, 'employee_id' => $employeeId, 'source_type' => $type,
            'source_id' => $id, 'nature' => $nature, 'occurred_on' => $occurred, 'known_on' => max($known, $occurred), 'known_on_origin' => $origin,
            'state' => DisciplineFact::STATE_ELIGIBLE, 'state_changed_at' => now(), 'state_changed_by' => $actorId, 'contest_status' => 'none',
            'lock_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $fact = $this->find($companyId, $type, $id);
        if ($inserted) {
            DisciplineFactEvent::record($fact, 'recorded', $actorId, ['nature' => $nature, 'state' => DisciplineFact::STATE_ELIGIBLE]);
        }

        return $fact;
    }

    private function transition(DisciplineFact $f, string $to, string $reason, ?int $actorId, bool $requireReason = false): DisciplineFact
    {
        if ($requireReason && $reason === '') {
            throw ValidationException::withMessages(['reason' => __('discipline.errors.reason_required')]);
        }

        return DB::transaction(function () use ($f, $to, $reason, $actorId) {
            $f = DisciplineFact::query()->lockForUpdate()->findOrFail($f->id);
            if ($f->state === $to) {
                return $f;
            }
            // D4 : only an ELIGIBLE fact moves here ; a reserved / sanctioned fact is the procedure's (D5), never touched
            if ($f->state !== DisciplineFact::STATE_ELIGIBLE) {
                DisciplineFactEvent::record($f, 'transition_refused', $actorId, ['from' => $f->state, 'to' => $to, 'reason' => $reason]);

                return $f;
            }
            $from = $f->state;
            $f->forceFill(['state' => $to, 'state_reason' => $reason, 'state_changed_at' => now(), 'state_changed_by' => $actorId, 'lock_version' => $f->lock_version + 1])->save();
            DisciplineFactEvent::record($f, 'state_changed', $actorId, ['from' => $from, 'to' => $to, 'reason' => $reason]);

            return $f;
        });
    }
}
