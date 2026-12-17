<?php

namespace App\Modules\Workforce\Contract\Amendments;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment as Amendment;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ADR-867 — amendment lifecycle. Every transition runs in a transaction with the CONTRACT row locked first, so two
 * concurrent operations on the same contract are serialised; stale versions (`expected_version`) are refused (409).
 *
 * Integrity rules:
 *  - an amendment belongs to ONE active principal contract and its effective date lies inside the contract period;
 *  - `before` is frozen at creation from the situation at the effective date and re-checked at signature and at
 *    application: if the situation changed meanwhile, the amendment must be regenerated (409);
 *  - two open amendments may not change the same field at the same or overlapping dates;
 *  - nothing is retroactive: an effective date in the past needs the dedicated right and a reason;
 *  - applying never rewrites history: original terms are frozen once in the contract metadata, compensation gets
 *    a new dated plan (the previous one is closed the day before), the position moves on the employee.
 */
final class AmendmentService
{
    public function create(EmploymentContract $contract, string $type, string $effectiveDate, array $changes, ?User $actor, ?string $reason = null, bool $allowPast = false): Amendment
    {
        return DB::transaction(function () use ($contract, $type, $effectiveDate, $changes, $actor, $reason, $allowPast) {
            // DOC-SIGN-01 r3 — employee first : the amendment insert takes a shared FK lock on the employee row
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $contract->company_id, $contract->employee_id);
            $contract = $this->lockContract($contract);
            $this->assertAmendable($contract);
            $day = CarbonImmutable::parse($effectiveDate)->startOfDay();
            $this->assertInPeriod($contract, $day);
            if ($day->lt(CarbonImmutable::today()) && ! ($allowPast && $reason)) {
                throw new AmendmentException(__('amendments.past_date'), 'effective_date');
            }
            if (! in_array($type, Amendment::TYPES, true)) {
                throw new AmendmentException(__('amendments.unknown_type'), 'type');
            }
            // C2.1 — a convention set on the contract is an exception to the company's / establishment's : justified
            if (array_key_exists('convention_collective_id', $changes) && $changes['convention_collective_id'] !== null && mb_strlen(trim((string) $reason)) < 5) {
                throw new AmendmentException(__('amendments.convention_reason_required'), 'reason');
            }

            $employee = Employee::withoutGlobalScopes()->where('company_id', $contract->company_id)->where('id', $contract->employee_id)->firstOrFail();
            $situation = ContractSituation::at($employee, $day->toDateString(), includeSigned: true);
            $normalized = [];
            foreach ($changes as $field => $after) {
                if (! array_key_exists($field, Amendment::FIELDS)
                    || (str_starts_with($field, 'forfait_') && $field !== 'forfait_days' && ! \App\Core\System\SchemaGate::ready('forfaits'))) { // Lot 4 : migration pending
                    throw new AmendmentException(__('amendments.field_not_amendable', ['field' => $field]), 'changes');
                }
                $after = $this->checkTerm($field, $after, (int) $contract->company_id);
                $before = $situation['values'][$field] ?? null;
                if ($this->same($before, $after)) {
                    continue; // nothing to change
                }
                $normalized[] = ['field' => $field, 'before' => $before, 'after' => $after];
            }
            if ($normalized === []) {
                throw new AmendmentException(__('amendments.nothing_changes'), 'changes');
            }
            $this->assertNoConflictingOpenAmendment($contract, array_column($normalized, 'field'), $day, null);
            $this->assertCompliant($contract, $situation, $normalized, $day, $reason);

            $amendment = Amendment::withoutGlobalScopes()->create([
                'company_id' => $contract->company_id, 'contract_id' => $contract->id, 'employee_id' => $contract->employee_id,
                'type' => $type, 'effective_date' => $day->toDateString(), 'status' => Amendment::STATUS_DRAFT,
                'changes' => $normalized, 'reason' => $reason, 'created_by' => $actor?->id, 'lock_version' => 0,
            ]);
            $this->audit($amendment, 'created', $actor);

            return $amendment;
        });
    }

    public function submitForSignature(Amendment $amendment, int $expectedVersion, ?User $actor, ?int $signatureRequestId = null): Amendment
    {
        return $this->transition($amendment, $expectedVersion, function (Amendment $a, EmploymentContract $contract) use ($signatureRequestId) {
            $this->assertStatus($a, [Amendment::STATUS_DRAFT]);
            $this->assertBeforeStillTrue($a);
            if ($signatureRequestId !== null) {
                $req = SignatureRequest::withoutGlobalScopes()->where('company_id', $a->company_id)->where('id', $signatureRequestId)->firstOrFail();
                if ($req->subject_type !== 'contract_amendment' || (int) $req->subject_id !== $a->id) {
                    throw new AmendmentException(__('amendments.foreign_signature'), 'signature_request_id');
                }
            }
            $a->forceFill(['status' => Amendment::STATUS_TO_SIGN, 'signature_mode' => $signatureRequestId ? 'electronic' : null, 'signature_request_id' => $signatureRequestId]);
        }, 'submitted', $actor);
    }

    /**
     * ADR-885 — generate the amendment document from a template (existing engine, subject `contract_amendment`) and
     * keep its reference on the amendment. Allowed while the amendment is draft or awaiting signature.
     */
    public function generateDocument(Amendment $amendment, int $expectedVersion, User $actor, string $templateCode): Amendment
    {
        $this->assertStatus($amendment, [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN]);
        if ((int) $amendment->lock_version !== $expectedVersion) {
            throw new StaleAmendmentException($amendment);
        }
        $doc = app(\App\Modules\Workforce\UseCases\GenerateDocumentUseCase::class)->execute(
            companyId: (int) $amendment->company_id, templateCode: $templateCode, subjectType: 'contract_amendment', subjectId: (int) $amendment->id, actorId: (int) $actor->id,
            storagePurpose: \App\Core\Storage\StoragePurpose::SystemMandatory, // ADR-963 : the written amendment is required
        );

        return $this->transition($amendment, $expectedVersion, function (Amendment $a) use ($doc) {
            $this->assertStatus($a, [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN]);
            $a->forceFill(['document_id' => $doc->id]);
        }, 'document_generated', $actor);
    }

    /**
     * ADR-885 — electronic signature through the existing signature module: a request on the amendment document
     * (employee + company representative), sent, then the amendment moves to « to sign » linked to that request.
     */
    public function requestElectronicSignature(Amendment $amendment, int $expectedVersion, User $actor): Amendment
    {
        $this->assertStatus($amendment, [Amendment::STATUS_DRAFT]);
        if (! $amendment->document_id) {
            throw new AmendmentException(__('amendments.document_required'), 'document_id');
        }
        $employee = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $amendment->company_id)->where('id', $amendment->employee_id)->get()->first();
        $email = $employee?->email ?: $employee?->user?->email;
        if (! $email) {
            throw new AmendmentException(__('amendments.employee_email_required'), 'signers');
        }
        $companyId = (int) $amendment->company_id;
        $req = app(\App\Modules\Workforce\Signature\UseCases\CreateSignatureRequestUseCase::class)->execute(
            companyId: $companyId, actorId: (int) $actor->id, generatedDocumentId: (int) $amendment->document_id,
            signers: [
                ['role' => 'employee', 'name' => trim($employee->first_name.' '.$employee->last_name), 'email' => $email, 'order' => 1, 'party_type' => 'employee', 'party_id' => $employee->id],
                ['role' => 'company_representative', 'name' => $actor->display_name ?: $actor->email, 'email' => $actor->email, 'order' => 2, 'party_type' => 'user', 'party_id' => $actor->id],
            ],
        );
        app(\App\Modules\Workforce\Signature\UseCases\SendSignatureRequestUseCase::class)->execute($companyId, (int) $actor->id, $req->id);

        return $this->submitForSignature($amendment->fresh(), $expectedVersion, $actor, $req->id);
    }

    /**
     * Record the signature. Electronic: the linked signature request must be COMPLETED (real state, ADR-772).
     * Recorded: HR attests a paper signature (needs the contracts right; the document reference is kept).
     */
    public function recordSignature(Amendment $amendment, int $expectedVersion, ?User $actor, ?int $documentId = null): Amendment
    {
        $result = $this->transition($amendment, $expectedVersion, function (Amendment $a) use ($actor, $documentId) {
            $this->assertStatus($a, [Amendment::STATUS_TO_SIGN]);
            if ($a->signature_mode === 'electronic') {
                $req = SignatureRequest::withoutGlobalScopes()->where('company_id', $a->company_id)->where('id', $a->signature_request_id)->first();
                if (! $req || $req->status !== 'completed') {
                    throw new AmendmentException(__('amendments.signature_pending'), 'status');
                }
            }
            $this->assertBeforeStillTrue($a);
            $this->assertNoConflictingOpenAmendment($this->contractOf($a), $a->changedFields(), CarbonImmutable::parse($a->effective_date), $a->id, signedOnly: true);
            $a->forceFill([
                'status' => Amendment::STATUS_SIGNED, 'signed_at' => now(), 'signed_by' => $actor?->id,
                'signature_mode' => $a->signature_mode ?? 'recorded', 'document_id' => $documentId ?? $a->document_id,
            ]);
        }, 'signed', $actor);

        if (CarbonImmutable::parse($result->effective_date)->lte(CarbonImmutable::today())) {
            $result = $this->apply($result, null);
        }

        return $result;
    }

    /** Apply a signed amendment whose effective date has come (scheduled daily, or immediately at signature). */
    public function apply(Amendment $amendment, ?User $actor): Amendment
    {
        return DB::transaction(function () use ($amendment, $actor) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $amendment->company_id, $amendment->employee_id); // r3 : employee → contract → amendment
            $contract = $this->lockContract($this->contractOf($amendment));
            $a = $this->lockAmendment($amendment);
            if ($a->status !== Amendment::STATUS_SIGNED || CarbonImmutable::parse($a->effective_date)->gt(CarbonImmutable::today())) {
                return $a;
            }
            $day = CarbonImmutable::parse($a->effective_date);
            $meta = $contract->metadata ?? [];
            // C2 : freeze EVERY amendable term once, from the original situation (rebuilt by ContractSituation, which
            // knows the `before` of older amendments) — so a past date is never read with an amended value.
            $employee = Employee::withoutGlobalScopes()->where('company_id', $contract->company_id)->where('id', $contract->employee_id)->firstOrFail();
            $situation = ContractSituation::at($employee, $contract->start_date->toDateString(), originalOnly: true);
            $origin = $situation['values'] ?? [];
            $meta['original_terms'] = ($meta['original_terms'] ?? []) + array_intersect_key($origin, array_flip(array_merge(
                Amendment::FROZEN_CONTRACT_FIELDS, ['job_role_id', 'work_location_id', 'classification', 'conditions'])));

            $comp = [];
            foreach ($a->changes as $change) {
                $field = $change['field'];
                $after = $change['after'];
                match (Amendment::FIELDS[$field] ?? null) {
                    'contract' => $contract->{$field} = $after,
                    'compensation' => $comp[$field] = $after,
                    'position' => $field === 'job_role_id'
                        ? Employee::withoutGlobalScopes()->where('company_id', $contract->company_id)->where('id', $contract->employee_id)->update(['job_role_id' => $after])
                        : $meta['work_location_id'] = $after,
                    'terms' => $meta[$field] = $after,
                    default => null,
                };
            }
            $contract->metadata = $meta;
            $contract->save();

            if ($comp !== []) {
                $current = CompensationPlan::withoutGlobalScopes()->where('contract_id', $contract->id)
                    ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $day->toDateString()))
                    ->orderByDesc('effective_from')->orderByDesc('id')->first();
                $base = $current ? $current->only(['compensation_type', 'base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents', 'currency', 'pay_frequency', 'overtime_rate_bps', 'benefits']) : ['currency' => \App\Core\Markets\MarketCurrency::ofCompany((int) $contract->company_id), 'pay_frequency' => 'monthly', 'compensation_type' => 'monthly'];
                if ($current) {
                    $current->forceFill(['effective_until' => $day->subDay()->toDateString()])->save();
                }
                CompensationPlan::withoutGlobalScopes()->create(array_merge($base, $comp, [
                    'company_id' => $contract->company_id, 'contract_id' => $contract->id, 'effective_from' => $day->toDateString(),
                    'effective_until' => null, 'metadata' => ['amendment_id' => $a->id] // ADR-924 : the overtime rate keeps its provenance
                        + ($current && isset(($current->metadata ?? [])['overtime_rate']) ? ['overtime_rate' => $current->metadata['overtime_rate']] : ($current ? [] : CompensationPlan::overtimeRateMetadata(null))),
                ]));
            }

            $a->forceFill(['status' => Amendment::STATUS_EFFECTIVE, 'applied_at' => now(), 'lock_version' => $a->lock_version + 1])->save();
            $this->audit($a, 'effective', $actor);

            return $a;
        });
    }

    /**
     * DOC-SIGN-01 — cancelling an amendment cancels, in the SAME transaction and through the signature engine's single
     * path, every signature still in progress on it (its request and any other request on its documents) : the employee
     * can no longer sign a cancelled amendment. A signature already COMPLETED (signed amendment cancelled before its
     * date) is evidence and stays as it is. Lock order = the signature completion's (request → contract → amendment).
     */
    public function cancel(Amendment $amendment, int $expectedVersion, ?User $actor, string $reason): Amendment
    {
        return DB::transaction(function () use ($amendment, $expectedVersion, $actor, $reason) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $amendment->company_id, $amendment->employee_id); // r3 : employee → requests → contract
            $this->lockActiveSignatures($amendment);
            $result = $this->transition($amendment, $expectedVersion, function (Amendment $a) use ($reason) {
                $this->assertStatus($a, [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN, Amendment::STATUS_SIGNED]);
                if ($a->status === Amendment::STATUS_SIGNED && CarbonImmutable::parse($a->effective_date)->lte(CarbonImmutable::today())) {
                    throw new AmendmentException(__('amendments.cannot_cancel_effective'), 'status');
                }
                $a->forceFill(['status' => Amendment::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            }, 'cancelled', $actor);
            $this->cancelSignaturesOf($result, $actor, 'Avenant annulé : '.$reason);

            return $result;
        });
    }

    /**
     * Contract ended / cancelled / replaced: open amendments not yet signed are cancelled with a reason — one by one (model
     * events : live refresh + audit), each with the signatures still in progress on it (DOC-SIGN-01).
     */
    public function cancelOpenForContract(EmploymentContract $contract, string $reason, ?User $actor = null): int
    {
        return DB::transaction(function () use ($contract, $reason, $actor) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $contract->company_id, $contract->employee_id); // r3 (callers of an exit already hold it)
            $open = Amendment::withoutGlobalScopes()->where('contract_id', $contract->id)
                ->whereIn('status', [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN])->orderBy('id')->get();
            foreach ($open as $a) {
                $this->lockActiveSignatures($a);
            }
            $count = 0;
            foreach ($open as $a) {
                $locked = $this->lockAmendment($a);
                if (! in_array($locked->status, [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN], true)) {
                    continue;
                }
                $locked->forceFill(['status' => Amendment::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'lock_version' => $locked->lock_version + 1])->save();
                $this->audit($locked, 'cancelled', $actor);
                $this->cancelSignaturesOf($locked, $actor, $reason);
                $count++;
            }

            return $count;
        });
    }

    /** Active signature requests of the amendment (its subject or its document), locked first. */
    private function lockActiveSignatures(Amendment $a): void
    {
        SignatureRequest::withoutGlobalScopes()->where('company_id', $a->company_id)
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('subject_type', 'contract_amendment')->where('subject_id', $a->id))
                ->when($a->document_id, fn ($d) => $d->orWhere('generated_document_id', $a->document_id)))
            ->whereNotIn('status', SignatureRequest::TERMINAL_STATUSES)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function cancelSignaturesOf(Amendment $a, ?User $actor, string $reason): int
    {
        $documentIds = \App\Core\Documents\GeneratedDocument::withoutGlobalScopes()->where('company_id', $a->company_id)
            ->where('subject_type', 'contract_amendment')->where('subject_id', $a->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return app(\App\Modules\Workforce\Signature\UseCases\CancelSignatureRequestUseCase::class)
            ->cancelActiveFor((int) $a->company_id, $actor?->id, $documentIds, 'contract_amendment', (int) $a->id, $reason);
    }

    // ── internals ───────────────────────────────────────────────────────

    private function transition(Amendment $amendment, int $expectedVersion, callable $mutate, string $action, ?User $actor): Amendment
    {
        return DB::transaction(function () use ($amendment, $expectedVersion, $mutate, $action, $actor) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee((int) $amendment->company_id, $amendment->employee_id); // r3 : employee → contract → amendment
            $contract = $this->lockContract($this->contractOf($amendment));
            $a = $this->lockAmendment($amendment);
            if ($a->lock_version !== $expectedVersion) {
                throw new StaleAmendmentException($a);
            }
            $mutate($a, $contract);
            $a->lock_version = $a->lock_version + 1;
            $a->save();
            $this->audit($a, $action, $actor);

            return $a;
        });
    }

    private function contractOf(Amendment $a): EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $a->company_id)->where('id', $a->contract_id)->firstOrFail();
    }

    private function lockAmendment(Amendment $a): Amendment
    {
        return Amendment::withoutGlobalScopes()->where('company_id', $a->company_id)->where('id', $a->id)->lockForUpdate()->firstOrFail();
    }

    private function lockContract(EmploymentContract $contract): EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $contract->company_id)->where('id', $contract->id)->lockForUpdate()->firstOrFail();
    }

    private function assertAmendable(EmploymentContract $contract): void
    {
        if (! in_array($contract->status, [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED], true)) {
            throw new AmendmentException(__('amendments.contract_not_active'), 'contract');
        }
    }

    private function assertInPeriod(EmploymentContract $contract, CarbonImmutable $day): void
    {
        if ($contract->start_date && $day->lt(CarbonImmutable::parse($contract->start_date))) {
            throw new AmendmentException(__('amendments.before_start'), 'effective_date');
        }
        if ($contract->end_date && $day->gt(CarbonImmutable::parse($contract->end_date))) {
            throw new AmendmentException(__('amendments.after_end'), 'effective_date');
        }
    }

    private function assertStatus(Amendment $a, array $allowed): void
    {
        if (! in_array($a->status, $allowed, true)) {
            throw new AmendmentException(__('amendments.bad_status', ['status' => __('amendments.statuses.'.$a->status)]), 'status');
        }
    }

    /** `before` must still match the situation at the effective date (another amendment may have changed it). */
    private function assertBeforeStillTrue(Amendment $a): void
    {
        $employee = Employee::withoutGlobalScopes()->where('company_id', $a->company_id)->where('id', $a->employee_id)->firstOrFail();
        $situation = ContractSituation::at($employee, CarbonImmutable::parse($a->effective_date)->toDateString());
        foreach ($a->changes as $change) {
            if (! $this->same($situation['values'][$change['field']] ?? null, $change['before'] ?? null)) {
                throw new StaleAmendmentException($a, __('amendments.stale_before'));
            }
        }
    }

    private function assertNoConflictingOpenAmendment(EmploymentContract $contract, array $fields, CarbonImmutable $day, ?int $exceptId, bool $signedOnly = false): void
    {
        $statuses = $signedOnly ? [Amendment::STATUS_SIGNED] : [Amendment::STATUS_DRAFT, Amendment::STATUS_TO_SIGN, Amendment::STATUS_SIGNED];
        $others = Amendment::withoutGlobalScopes()->where('contract_id', $contract->id)->whereIn('status', $statuses)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->get(); // strict: one open amendment per field
        foreach ($others as $o) {
            $overlap = array_intersect($fields, $o->changedFields());
            if ($overlap !== []) {
                throw new AmendmentException(__('amendments.conflict_open', ['id' => $o->id, 'fields' => implode(', ', array_map(fn ($f) => __('amendments.fields.'.$f), $overlap))]), 'changes');
            }
        }
    }

    /** C2 (ADR-907) — a regime / classification / establishment value must be well-formed (no legal bound : C4). */
    private function checkTerm(string $field, mixed $after, int $companyId): mixed
    {
        $bad = fn () => throw new AmendmentException(__('amendments.invalid_value', ['field' => __('amendments.fields.'.$field)]), 'changes');
        if ($after === '') {
            $after = null;
        }
        if ($field === 'benefits') { // M-D.2 : every line complete, every fact stated by the company ; none → no benefit
            try {
                return \App\Core\Workforce\Services\BenefitLines::normalize($after);
            } catch (\InvalidArgumentException $e) {
                [$what, $line] = array_pad(explode(':', $e->getMessage()), 2, null);
                throw new AmendmentException(__('amendments.benefit_invalid', ['line' => $line ?? '—', 'what' => __('amendments.benefit_facts.'.$what)]), 'changes');
            }
        }
        if ($after === null) {
            return null;
        }
        match ($field) {
            'time_basis' => in_array($after, EmploymentContract::TIME_BASES, true) ?: $bad(),
            'work_model_key' => in_array($after, EmploymentContract::WORK_MODELS, true) ?: $bad(),
            'forfait_days' => (is_numeric($after) && (int) $after >= 1 && (int) $after <= 366) ?: $bad(),
            'forfait_reference_start' => (is_string($after) && preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $after)) ?: $bad(),
            'forfait_hours_volume' => (is_numeric($after) && (float) $after > 0 && (float) $after <= 3000) ?: $bad(),
            'forfait_hours_period' => in_array($after, ['week', 'month', 'year'], true) ?: $bad(),
            'professional_category' => (is_string($after) && mb_strlen(trim($after)) <= 64) ?: $bad(),
            'classification_coefficient' => (is_string($after) && mb_strlen(trim($after)) <= 32) ?: $bad(),
            'establishment_id' => \App\Core\Workforce\Establishment::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('archived_at')->whereKey((int) $after)->exists() ?: $bad(),
            'category_ref_id' => (function () use ($after, $companyId, $bad) { try { \App\Modules\Workforce\UseCases\CreateContractUseCase::checkCategory((int) $after, $companyId); return true; } catch (\DomainException) { return $bad(); } })(),
            default => true,
        };

        return match ($field) {
            'forfait_days', 'establishment_id', 'category_ref_id' => (int) $after,
            'forfait_hours_volume' => (float) $after,
            'professional_category', 'classification_coefficient' => trim($after),
            default => $after,
        };
    }

    /** ADR-928 — the RESULTING terms pass the same contractual controls as a new contract (pay, part time, package) */
    private function assertCompliant(EmploymentContract $contract, array $situation, array $normalized, CarbonImmutable $day, ?string $reason): void
    {
        $after = array_merge((array) $situation['values'], array_column($normalized, 'after', 'field'));
        $changed = array_column($normalized, 'field');
        $result = (clone $contract)->forceFill(array_intersect_key($after, array_flip(Amendment::FROZEN_CONTRACT_FIELDS)));
        $company = \App\Core\Models\Company::find($contract->company_id);
        try {
            if (array_intersect($changed, ['base_salary_cents', 'hourly_rate_cents', 'compensation_type', 'weekly_hours', 'classification_coefficient', 'category_ref_id']) !== []) {
                \App\Modules\Workforce\Compliance\ContractCompliance::pay($company, $result, $day->toDateString(), (string) ($after['compensation_type'] ?? 'monthly'),
                    isset($after['base_salary_cents']) ? (int) $after['base_salary_cents'] : null, isset($after['hourly_rate_cents']) ? (int) $after['hourly_rate_cents'] : null,
                    isset($after['weekly_hours']) ? (float) $after['weekly_hours'] : null);
            }
            if (array_intersect($changed, ['weekly_hours', 'time_basis']) !== []) {
                \App\Modules\Workforce\Compliance\ContractCompliance::partTime($company, $result, $day->toDateString(), isset($after['weekly_hours']) ? (float) $after['weekly_hours'] : null, $reason);
            }
            if (in_array('forfait_days', $changed, true)) {
                \App\Modules\Workforce\Compliance\ContractCompliance::forfait($company, $result, $day->toDateString(), isset($after['forfait_days']) ? (int) $after['forfait_days'] : null);
            }
        } catch (\DomainException $e) {
            throw new AmendmentException($e->getMessage(), 'changes');
        }
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) { // M-D.2 : benefits — no line on either side is the same as none
            // key by key, whatever order a JSON column stored the keys in (MariaDB reorders them) ; the lines keep their order
            $canon = function ($v) use (&$canon) {
                if (! is_array($v)) {
                    return $v;
                }
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($canon, $v);
            };

            return json_encode($canon($a ?: [])) === json_encode($canon($b ?: []));
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b || ((string) ($a ?? '') === (string) ($b ?? ''));
    }

    private function audit(Amendment $a, string $action, ?User $actor): void
    {
        try {
            app(AuditLogger::class)->logCompany($a->company_id, 'workforce.contract_amendment.'.$action, 'contract_amendment', (string) $a->id, [
                'actorId' => $actor?->id,
                'diffAfter' => ['contract_id' => $a->contract_id, 'employee_id' => $a->employee_id, 'effective_date' => $a->effective_date?->toDateString(), 'fields' => $a->changedFields()],
            ]);
        } catch (\Throwable) {
            // audit must never break the business write
        }
    }
}
