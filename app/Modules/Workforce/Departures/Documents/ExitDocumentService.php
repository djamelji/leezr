<?php

namespace App\Modules\Workforce\Departures\Documents;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\DocumentType;
use App\Core\Documents\GeneratedDocument;
use App\Core\Documents\MemberDocument;
use App\Core\Documents\Services\DocumentPdfGenerator;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\ExitDocument;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\Departures\Settlement\ExitSettlementService;
use App\Modules\Workforce\UseCases\GenerateDocumentUseCase;
use Carbon\CarbonImmutable;
use Database\Seeders\ExitDocumentTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-943 (ADR-937 P3) — the exit documents of a departure, prepared from what Leezr already holds (departure, contracts,
 * settlement, pre-payroll) through the EXISTING document engine : a version = a GeneratedDocument (template + variables +
 * PDF + registry), the official France Travail certificate = a vault document (versioned upload). No other PDF engine.
 *
 *   state        to_prepare · missing_info · ready_to_check · validated · handed_over (derived : the data decide, never a flag)
 *   correct      only the authorised fields, with a reason (history kept) ; a validated / handed document goes back to
 *                « to prepare » and a NEW version is generated — the earlier versions stay archived
 *   validate     the current version, up to date, nothing missing (France Travail : the official certificate attached)
 *   hand over    date + method (+ note) ; the person's signature is never a condition (of the pay or of the departure)
 *   release      the person sees only VALIDATED versions (her own documents, during her personal access too)
 * The legal content comes from the validated rule `exit_documents` (official text). ADR-944 : without it, the documents are
 * still prepared, followed and handed over, flagged « manual verification required » — the validator confirms the manual
 * check explicitly, and nothing is presented as legally verified (the rule-driven mentions are left out, never guessed).
 * Payment of the receipt : exported (pre-payroll sent to the payroll software — not a payment) · declared (payment date
 * stated by the employer) · confirmed (a bank reconciliation recorded with the operation reference — Leezr holds no bank proof).
 * The settlement receipt lists only sums PAID : validated, in an EXPORTED payroll period, with the payment date stated —
 * never the provisional pre-payroll.
 */
final class ExitDocumentService
{
    public const KINDS = ['work_certificate', 'settlement_receipt', 'unemployment_certificate'];

    /** documents that carry pay : read, prepared and validated with `workforce.compensation_read` only */
    public const EMBEDS_PAY = ['settlement_receipt', 'unemployment_certificate'];

    public const CORRECTIONS = [
        'work_certificate' => ['jobs_text' => 'text', 'place' => 'text'],
        'settlement_receipt' => ['payment_date' => 'date', 'net_paid' => 'cents', 'place' => 'text'],
        'unemployment_certificate' => ['jobs_text' => 'text', 'place' => 'text'],
    ];

    public const HANDOVER_METHODS = ['hand', 'post', 'email', 'portal'];

    public const OFFICIAL_TYPE = 'france_travail_certificate';

    private const SUM_KEYS = ['final_pay', 'exit_month_proration', 'paid_leave_indemnity', 'notice_indemnity', 'notice_paid_leave', 'dismissal_indemnity',
        'conventional_break_indemnity', 'end_of_fixed_term_indemnity', 'compensatory_rest', 'other_element'];

    public function overview(Company $company, Employee $e, bool $canPay): ?array
    {
        $date = $e->metadata['departure']['termination_date'] ?? null;
        if (! $date) {
            return null;
        }
        $rows = $this->rows($e, $date)->keyBy('kind');
        $docs = array_map(fn ($k) => $this->present($company, $e, $k, $rows->get($k), $canPay), self::KINDS);

        return ['termination_date' => $date, 'documents' => $docs, 'counts' => self::counts($docs)];
    }

    /** counts only (the person file) : no content, no amount */
    public static function counts(array $docs): array
    {
        $by = collect($docs)->countBy('state');

        return ['total' => count($docs), 'handed_over' => (int) ($by['handed_over'] ?? 0), 'validated' => (int) ($by['validated'] ?? 0),
            'ready_to_check' => (int) ($by['ready_to_check'] ?? 0), 'missing_info' => (int) ($by['missing_info'] ?? 0), 'to_prepare' => (int) ($by['to_prepare'] ?? 0)];
    }

    public function preview(Company $company, Employee $e, string $kind): string
    {
        $data = $this->data($company, $e, $kind, $this->row($e, $kind));
        if ($data['missing']) {
            throw ValidationException::withMessages(['document' => [__('exit_documents.missing_info')]]);
        }
        $template = DocumentTemplateResolver::resolve((int) $company->id, ExitDocumentTemplateSeeder::CODES[$kind]);

        return app(DocumentPdfGenerator::class)->renderHtml($template, array_merge(DocumentVariableResolver::resolve('employee', $e, $company), $data['variables']));
    }

    public function generate(Company $company, Employee $e, string $kind, User $actor): ExitDocument
    {
        return DB::transaction(function () use ($company, $e, $kind, $actor) {
            $row = $this->lockedRow($e, $kind);
            if ($row->status !== 'open') {
                throw ValidationException::withMessages(['document' => [__('exit_documents.correct_first')]]);
            }
            $data = $this->data($company, $e, $kind, $row);
            if ($data['missing']) {
                throw ValidationException::withMessages(['document' => [__('exit_documents.missing_info')]]);
            }
            $versions = (array) $row->versions;
            $current = end($versions) ?: null;
            if ($current && $current['fingerprint'] === $data['fingerprint']) {
                return $row; // the current version already holds these data : never a duplicate
            }
            $n = count($versions) + 1;
            $doc = app(GenerateDocumentUseCase::class)->execute((int) $company->id, ExitDocumentTemplateSeeder::CODES[$kind], 'employee', (int) $e->id, (int) $actor->id,
                extraMetadata: ['exit_document' => ['id' => $row->id, 'kind' => $kind, 'version' => $n]], extraVariables: $data['variables'],
                versionScope: "exit{$row->id}v{$n}", vault: false, storagePurpose: \App\Core\Storage\StoragePurpose::LegallyDue); // ADR-963 : R1234-9
            $versions[] = ['version' => $n, 'generated_document_id' => $doc->id, 'fingerprint' => $data['fingerprint'], 'by' => $actor->id, 'at' => now()->toIso8601String(), 'released' => false];
            $row->versions = $versions;
            $this->trace($row, $e, 'generated', $actor, ['version' => $n, 'generated_document_id' => $doc->id]);

            return $row;
        });
    }

    public function correct(Employee $e, string $kind, string $field, mixed $value, string $reason, User $actor): ExitDocument
    {
        $type = self::CORRECTIONS[$kind][$field] ?? throw ValidationException::withMessages(['field' => [__('exit_documents.field_not_allowed')]]);
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => [__('settlement.reason_required')]]);
        }
        $value = match ($type) {
            'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 1000 ? trim($value) : throw ValidationException::withMessages(['value' => [__('exit_documents.value_invalid')]]),
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : throw ValidationException::withMessages(['value' => [__('exit_documents.value_invalid')]]),
            'cents' => is_numeric($value) && (int) $value >= 0 ? (int) $value : throw ValidationException::withMessages(['value' => [__('exit_documents.value_invalid')]]),
        };

        return DB::transaction(function () use ($e, $kind, $field, $value, $reason, $actor) {
            $row = $this->lockedRow($e, $kind);
            $c = (array) $row->corrections;
            $before = $c[$field] ?? null;
            $c[$field] = ['value' => $value, 'reason' => trim($reason), 'by' => $actor->id, 'at' => now()->toIso8601String(),
                'history' => array_merge((array) ($before['history'] ?? []), $before ? [array_intersect_key($before, array_flip(['value', 'reason', 'by', 'at']))] : [])];
            $row->corrections = $c;
            if ($row->status !== 'open') { // a validated or handed document is corrected by a NEW version : the earlier ones stay archived
                $this->trace($row, $e, 'reopened', $actor, ['from' => $row->status, 'field' => $field]);
                $row->fill(['status' => 'open', 'validated_by' => null, 'validated_at' => null]);
            }
            $this->trace($row, $e, 'corrected', $actor, ['field' => $field, 'reason' => trim($reason)]);

            return $row;
        });
    }

    public function validate(Company $company, Employee $e, string $kind, User $actor, bool $manualCheckConfirmed = false): ExitDocument
    {
        return DB::transaction(function () use ($company, $e, $kind, $actor, $manualCheckConfirmed) {
            $row = $this->lockedRow($e, $kind);
            $data = $this->data($company, $e, $kind, $row);
            $versions = (array) $row->versions;
            $current = end($versions) ?: null;
            if ($row->status !== 'open' || $data['missing'] || ! $current || $current['fingerprint'] !== $data['fingerprint'] || $data['requires']) {
                throw ValidationException::withMessages(['document' => [__('exit_documents.not_ready')]]);
            }
            $manual = $data['legal']['manual_check'];
            if ($manual && ! $manualCheckConfirmed) {
                throw ValidationException::withMessages(['manual_check' => [__('exit_documents.manual_check_required')]]);
            }
            $versions[count($versions) - 1]['released'] = true;
            $row->fill(['versions' => $versions, 'status' => 'validated', 'validated_by' => $actor->id, 'validated_at' => now()]);
            $this->trace($row, $e, 'validated', $actor, ['version' => $current['version']] + ($manual ? ['manual_check_confirmed' => true] : []));

            return $row;
        });
    }

    public function handOver(Employee $e, string $kind, string $date, string $method, ?string $note, User $actor): ExitDocument
    {
        if (! in_array($method, self::HANDOVER_METHODS, true) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > now()->toDateString()) {
            throw ValidationException::withMessages(['handover' => [__('exit_documents.value_invalid')]]);
        }

        return DB::transaction(function () use ($e, $kind, $date, $method, $note, $actor) {
            $row = $this->lockedRow($e, $kind);
            if ($row->status !== 'validated') {
                throw ValidationException::withMessages(['document' => [__('exit_documents.validate_first')]]);
            }
            $versions = (array) $row->versions;
            $row->fill(['status' => 'handed_over', 'handover' => ['date' => $date, 'method' => $method, 'note' => $note ? mb_substr(trim($note), 0, 500) : null,
                'by' => $actor->id, 'at' => now()->toIso8601String(), 'version' => end($versions)['version'] ?? null]]);
            $this->trace($row, $e, 'handed_over', $actor, ['date' => $date, 'method' => $method]);

            return $row;
        });
    }

    /** France Travail : the official certificate (made in the DSN / the employer space) is attached through the vault upload */
    public function attachOfficial(Company $company, Employee $e, array $files, User $actor): ExitDocument
    {
        $type = DocumentType::where('code', self::OFFICIAL_TYPE)->first();
        if (! $type) {
            \App\Core\Documents\DocumentTypeCatalog::sync();
            $type = DocumentType::where('code', self::OFFICIAL_TYPE)->firstOrFail();
        }
        $user = $e->user_id ? User::find($e->user_id) : null;
        $subject = $user ? \App\Core\Documents\DocumentSubject::user($user->id) : \App\Core\Documents\DocumentSubject::employee($e->id);
        $doc = app(\App\Core\Documents\Services\SubjectDocumentUploadService::class)->store($company, $subject, $user, $type, $files, null, $actor->id, $actor, legallyDue: true); // ADR-962.93 : employer's obligation (R1234-9), never blocked by the quota

        return DB::transaction(function () use ($e, $doc, $actor) {
            $row = $this->lockedRow($e, 'unemployment_certificate');
            $row->official_member_document_id = $doc->id;
            if ($row->status !== 'open') {
                $this->trace($row, $e, 'reopened', $actor, ['from' => $row->status, 'field' => 'official_document']);
                $row->fill(['status' => 'open', 'validated_by' => null, 'validated_at' => null]);
            }
            $this->trace($row, $e, 'official_attached', $actor, ['member_document_id' => $doc->id]);

            return $row;
        });
    }

    /**
     * ADR-944 — the payment of the receipt confirmed by a bank reconciliation the employer recorded (operation reference
     * and debit date) : only after a declared payment date ; it never reopens the receipt (its content is unchanged).
     */
    public function confirmPayment(Employee $e, string $reference, string $debitedOn, User $actor): ExitDocument
    {
        $reference = trim($reference);
        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 100 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $debitedOn) || ! strtotime($debitedOn) || $debitedOn > now()->toDateString()) {
            throw ValidationException::withMessages(['payment' => [__('exit_documents.value_invalid')]]);
        }

        return DB::transaction(function () use ($e, $reference, $debitedOn, $actor) {
            $row = $this->lockedRow($e, 'settlement_receipt');
            if (empty($row->corrections['payment_date']['value'])) {
                throw ValidationException::withMessages(['payment' => [__('exit_documents.payment_not_declared')]]);
            }
            $before = $row->payment_confirmation;
            $row->payment_confirmation = ['reference' => $reference, 'debited_on' => $debitedOn, 'by' => $actor->id, 'at' => now()->toIso8601String(),
                'history' => array_merge((array) ($before['history'] ?? []), $before ? [array_intersect_key($before, array_flip(['reference', 'debited_on', 'by', 'at']))] : [])];
            $this->trace($row, $e, 'payment_confirmed', $actor, ['date' => $debitedOn]);

            return $row;
        });
    }

    /** exported · declared · confirmed (null : nothing paid yet through an exported period) */
    private static function payment(?ExitDocument $row, array $data): array
    {
        $declared = $row?->corrections['payment_date']['value'] ?? null;
        $confirmed = $row?->payment_confirmation;
        $status = match (true) {
            ! $data['paid_exported'] => 'not_exported',
            ! $declared => 'exported',
            ! $confirmed => 'declared',
            default => 'confirmed',
        };

        return ['status' => $status, 'declared_date' => $declared,
            'confirmation' => $confirmed ? array_intersect_key($confirmed, array_flip(['reference', 'debited_on', 'at'])) : null];
    }

    public function version(Employee $e, string $kind, int $documentId): GeneratedDocument
    {
        $row = $this->row($e, $kind);
        abort_unless($row && collect((array) $row->versions)->contains('generated_document_id', $documentId), 404);

        return GeneratedDocument::withoutGlobalScopes()->where('company_id', $e->company_id)->findOrFail($documentId);
    }

    /** the generated versions the person must NOT see (not validated) — read by her own document list and download */
    public static function unreleased(int $companyId, int $employeeId): array
    {
        return ExitDocument::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->get(['versions'])
            ->flatMap(fn ($r) => collect((array) $r->versions)->where('released', false)->pluck('generated_document_id'))->map(fn ($id) => (int) $id)->all();
    }

    /** a generated document that is an exit document carrying pay (registry access : compensation permission) */
    public static function carriesPay(GeneratedDocument $d): bool
    {
        return in_array($d->metadata['exit_document']['kind'] ?? null, self::EMBEDS_PAY, true);
    }

    // ── internals ──

    private function present(Company $company, Employee $e, string $kind, ?ExitDocument $row, bool $canPay): array
    {
        $restricted = in_array($kind, self::EMBEDS_PAY, true) && ! $canPay;
        $data = $this->data($company, $e, $kind, $row);
        $versions = (array) ($row?->versions ?? []);
        $current = end($versions) ?: null;
        $upToDate = $current && $current['fingerprint'] === $data['fingerprint'];
        $state = match (true) {
            $row?->status === 'handed_over' => 'handed_over',
            $row?->status === 'validated' => 'validated',
            (bool) $data['missing'] => 'missing_info',
            $upToDate => 'ready_to_check',
            default => 'to_prepare',
        };
        $official = $kind === 'unemployment_certificate' && $row?->official_member_document_id
            ? MemberDocument::withoutGlobalScopes()->where('company_id', $e->company_id)->whereKey($row->official_member_document_id)->first(['id', 'file_name', 'updated_at']) : null;

        return [
            'kind' => $kind, 'state' => $state, 'restricted' => $restricted,
            'missing' => $data['missing'], 'requires' => $state === 'ready_to_check' ? $data['requires'] : [],
            'outdated' => $current !== null && ! $upToDate && $row?->status === 'open',
            'versions' => array_map(fn ($v) => array_intersect_key($v, array_flip(['version', 'generated_document_id', 'at', 'released'])), array_reverse($versions)),
            'corrections' => $restricted ? null : array_map(fn ($c) => array_intersect_key($c, array_flip(['value', 'reason', 'at', 'history'])), (array) ($row?->corrections ?? [])),
            'allowed_corrections' => array_keys(self::CORRECTIONS[$kind]),
            'official' => $official ? ['id' => $official->id, 'file_name' => $official->file_name, 'at' => $official->updated_at?->toIso8601String()] : null,
            'validated_at' => $row?->validated_at?->toIso8601String(), 'handover' => $row?->handover,
            'history' => array_map(fn ($h) => array_intersect_key($h, array_flip(['action', 'at', 'version', 'field', 'date', 'method'])), (array) ($row?->history ?? [])),
            'legal' => $data['legal'],
            'payment' => $kind === 'settlement_receipt' && ! $restricted ? self::payment($row, $data) : null,
        ];
    }

    /** @return array{variables: array, missing: list<string>, requires: list<string>, fingerprint: string, legal: array} */
    private function data(Company $company, Employee $e, string $kind, ?ExitDocument $row): array
    {
        $dep = (array) ($e->metadata['departure'] ?? []);
        $date = (string) ($dep['termination_date'] ?? '');
        $corr = fn (string $k) => $row?->corrections[$k]['value'] ?? null;
        $contracts = EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereNotIn('status', ['draft', 'cancelled'])->when($e->hire_date, fn ($q) => $q->whereDate('start_date', '>=', $e->hire_date->toDateString()))
            ->orderBy('start_date')->get();
        $last = $contracts->last();
        $rule = CountingRules::read($company, $last, $date ?: now()->toDateString(), 'exit_documents');
        $ruleValue = $rule['usable'] ? (array) $rule['value'] : []; // ADR-944 : an unvalidated rule's value is never read into a document
        $missing = []; // ADR-944 : no validated rule → prepared under « manual verification required » (legal.manual_check), never blocked
        $lang = substr((string) (\App\Core\Markets\Market::query()->where('key', $company->market_key)->value('locale') ?: 'fr'), 0, 2); // the document speaks the Market's language
        $f = fn (?string $d) => $d ? CarbonImmutable::parse($d)->locale($lang)->translatedFormat('j F Y') : '';
        $tr = fn (string $k, array $p = []) => __($k, $p, $lang);
        $notice = (array) ($dep['notice'] ?? []);
        // the contract ends at the end of a notice the employer waived (paid, L1234-5), else on the last day
        $end = (($dep['notice_decision'] ?? null) === 'waived_by_employer' && ! empty($notice['required_end']) && $notice['required_end'] > $date) ? $notice['required_end'] : $date;
        $jobs = $contracts->map(function (EmploymentContract $c) use ($f, $end) {
            $title = (string) (\App\Modules\Workforce\Contract\SmartContract::functionOf($c)?->title ?: $c->professional_category ?: '');

            return $title === '' ? null : $title.' du '.$f($c->start_date?->toDateString()).' au '.$f(min($c->end_date?->toDateString() ?? $end, $end));
        });
        $jobsText = $corr('jobs_text') ?? ($jobs->contains(null) || $jobs->isEmpty() ? null : $jobs->implode(' ; '));
        $place = $corr('place') ?? trim(preg_replace('/^\d{4,5}\s*/', '', (string) (\App\Company\Fields\ReadModels\CompanyLegalIdentity::documentLines(\App\Company\Fields\ReadModels\CompanyLegalIdentity::for($company))['city'] ?? '')));
        $v = [
            'exit.entry_date_formatted' => $f($e->hire_date?->toDateString()), 'exit.exit_date_formatted' => $f($end), 'exit.last_worked_day_formatted' => $f($date),
            'exit.issue_date_formatted' => $f(now()->toDateString()), 'exit.place' => (string) $place, 'exit.jobs_text' => (string) $jobsText,
            'exit.end_kind_label' => $tr('exit_documents.end_kind.'.($dep['end_kind'] ?? 'other')), 'exit.contract_type_label' => strtoupper((string) ($last?->contract_type ?? '')),
        ];
        foreach (['hire_date' => ! $e->hire_date, 'termination_date' => $date === '', 'jobs' => $kind !== 'settlement_receipt' && ! $jobsText, 'place' => ! $place] as $k => $isMissing) {
            if ($isMissing) {
                $missing[] = $k;
            }
        }
        $requires = [];
        $settlement = app(ExitSettlementService::class)->settlement($e);
        $items = $settlement ? $settlement->items()->withoutGlobalScopes()->get() : collect();
        $runs = PayrollRun::withoutGlobalScopes()->where('company_id', $e->company_id)->whereIn('id', $items->pluck('payroll_run_id')->filter()
            ->merge($items->where('item_key', 'final_pay')->map(fn ($i) => $i->justification['run_id'] ?? null)->filter()))->pluck('status', 'id');
        $money = fn (?int $c) => $c === null ? '' : number_format($c / 100, 2, ',', ' ').' €';
        if ($kind === 'settlement_receipt') {
            $total = 0;
            $exported = true;
            if (! $settlement) {
                $missing[] = 'settlement';
            }
            foreach (self::SUM_KEYS as $k) {
                $i = $items->firstWhere('item_key', $k);
                $paid = null;
                if ($i && $i->state === 'in_payroll') {
                    $runs->get($i->justification['run_id'] ?? 0) === PayrollRun::STATUS_EXPORTED ? $paid = (int) $i->gross_cents : [$missing[] = 'payroll_not_exported', $exported = false];
                } elseif ($i && $i->state === 'validated' && (int) $i->gross_cents !== 0) { // a validated zero (not due) pays nothing
                    if (! $i->payroll_run_id) {
                        $missing[] = 'settlement_not_transmitted';
                        $exported = false;
                    } elseif ($runs->get($i->payroll_run_id) !== PayrollRun::STATUS_EXPORTED) {
                        $missing[] = 'payroll_not_exported';
                        $exported = false;
                    } else {
                        $paid = (int) $i->gross_cents;
                    }
                } elseif ($i && in_array($i->state, ['computed', 'to_check', 'not_computable'], true)) {
                    $missing[] = 'settlement_not_validated';
                    $exported = false;
                }
                $v["exit.sum.{$k}"] = $paid ? $money($paid) : '';
                $total += (int) $paid;
            }
            if (! $corr('payment_date')) {
                $missing[] = 'payment_date';
            }
            $v += ['exit.sum_total' => $money($total), 'exit.payment_date_formatted' => $f($corr('payment_date')), 'exit.net_paid' => $corr('net_paid') !== null ? $money((int) $corr('net_paid')) : '',
                'exit.denunciation_months' => (string) ($ruleValue['settlement_receipt']['denunciation_months'] ?? '')];
        }
        if ($kind === 'unemployment_certificate') {
            $history = PayrollLine::withoutGlobalScopes()->where('workforce_payroll_lines.company_id', $e->company_id)->where('employee_id', $e->id)
                ->join('workforce_payroll_runs as r', 'r.id', '=', 'workforce_payroll_lines.payroll_run_id')->whereIn('r.status', [PayrollRun::STATUS_VALIDATED, PayrollRun::STATUS_EXPORTED])
                ->whereDate('r.period_start', '<=', $date ?: now()->toDateString())->orderByDesc('r.period_start')->limit(12)->get(['r.period_start', 'workforce_payroll_lines.gross_basis_cents']);
            $headcount = Employee::withoutGlobalScopes()->where('company_id', $e->company_id)->whereIn('status', [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE])->count();
            $from = (int) ($ruleValue['unemployment_certificate']['electronic_from_headcount'] ?? 0);
            $indemnities = $items->where('state', 'validated')->whereNotIn('item_key', ['final_pay', 'exit_month_proration'])->where('gross_cents', '!=', 0)
                ->map(fn ($i) => $tr('exit_documents.sum.'.$i->item_key).' : '.$money((int) $i->gross_cents));
            $v += ['exit.salaries_text' => $history->isEmpty() ? $tr('exit_documents.to_complete') : $history->map(fn ($l) => substr((string) $l->period_start, 0, 7).' : '.$money((int) $l->gross_basis_cents))->implode(' ; '),
                'exit.indemnities_text' => $indemnities->isEmpty() ? $tr('exit_documents.none_validated') : $indemnities->implode(' ; '),
                'exit.notice_text' => ! empty($notice['required_end']) ? $tr('exit_documents.notice', ['end' => $f($notice['required_end']), 'decision' => $tr('exit_documents.notice_decision.'.($dep['notice_decision'] ?? 'worked'))]) : $tr('exit_documents.no_notice'),
                'exit.electronic_required' => $from > 0 && $headcount >= $from ? 'oui' : '', 'exit.electronic_from_headcount' => (string) $from];
            if (! $row?->official_member_document_id) {
                $requires[] = 'official_document';
            }
        }
        $stable = array_diff_key($v, array_flip(['exit.issue_date_formatted']));
        ksort($stable);

        return ['variables' => $v, 'missing' => array_values(array_unique($missing)), 'requires' => $requires, 'fingerprint' => hash('sha256', json_encode([$kind, $stable])),
            'paid_exported' => $kind === 'settlement_receipt' && $settlement && ($exported ?? false),
            'legal' => ['reference' => $rule['usable'] ? ($rule['reference'] ?? null) : null, 'status' => $rule['status'], 'manual_check' => ! $rule['usable'],
                'demo' => $rule['usable'] && ($rule['source'] ?? null) === \App\Modules\Workforce\Departures\Settlement\ExitSettlementEngine::RECIPE_FIXTURE_SOURCE]];
    }

    private function rows(Employee $e, string $date)
    {
        return ExitDocument::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereDate('termination_date', $date)->get();
    }

    private function row(Employee $e, string $kind): ?ExitDocument
    {
        $date = $e->metadata['departure']['termination_date'] ?? null;

        return $date ? $this->rows($e, $date)->firstWhere('kind', $kind) : null;
    }

    private function lockedRow(Employee $e, string $kind): ExitDocument
    {
        if (! in_array($kind, self::KINDS, true)) {
            abort(404);
        }
        $date = $e->metadata['departure']['termination_date'] ?? throw ValidationException::withMessages(['departure' => [__('settlement.no_departure')]]);
        $q = fn () => ExitDocument::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereDate('termination_date', $date)->where('kind', $kind)->lockForUpdate()->first();

        return $q() ?? (function () use ($e, $date, $kind, $q) {
            try {
                ExitDocument::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'termination_date' => $date, 'kind' => $kind, 'status' => 'open']);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // a concurrent first action created it : read it back
            }

            return $q();
        })();
    }

    private function trace(ExitDocument $row, Employee $e, string $action, User $actor, array $meta): void
    {
        $row->history = array_merge((array) $row->history, [['action' => $action, 'by' => $actor->id, 'at' => now()->toIso8601String()] + $meta]);
        $row->save();
        app(AuditLogger::class)->logCompany((int) $e->company_id, "exit_document.{$action}", 'employee', (string) $e->id,
            ['actorId' => $actor->id, 'metadata' => ['kind' => $row->kind, 'category' => 'workforce.documents'] + array_intersect_key($meta, array_flip(['version', 'field', 'date', 'method']))]);
    }
}
