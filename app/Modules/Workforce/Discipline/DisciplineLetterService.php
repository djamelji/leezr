<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Documents\Services\DocumentPdfGenerator;
use App\Core\Documents\Services\DocumentTemplateResolver;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\UseCases\GenerateDocumentUseCase;
use Carbon\CarbonImmutable;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-962.83 (D5b2b) — disciplinary letters PREPARED from the existing document engine (no other engine) :
 *  - three purposes : convocation (interview path, before convoking), sanction (the decided measure, before notifying),
 *    cancellation (before cancelling) ;
 *  - closed, typed variables, communicable only : company and employee identity, the facts as the employee was told them
 *    (date, nature, the communicable summary of an incident), the measure, a communicable motivation written for the
 *    letter, the interview (date, time, place), the place and date of the letter, the signatory — never the internal
 *    decision text, a description, a witness ;
 *  - previewed (the same rendering), then generated : a frozen PDF (GeneratedDocument, template code + version), its
 *    SHA-256 (integrity of the file — never a signature, never a proof of receipt), a piece of the case ;
 *  - a sanction letter holds the decision VERSION it was written for : once the decision changes it can no longer be used
 *    (derived). A notified letter is never overwritten : using a prepared letter records it as the notified one.
 */
final class DisciplineLetterService
{
    public const PURPOSES = ['convocation', 'sanction', 'cancellation'];

    /** @return array{code: string, fields: list<string>} */
    public function spec(DisciplineCase $c, string $purpose): array
    {
        return match ($purpose) {
            'convocation' => ['code' => DisciplineLetterTemplateSeeder::CODES['convocation'], 'fields' => ['place', 'signatory_name', 'signatory_title', 'interview_on', 'interview_time', 'interview_place']],
            'sanction' => ['code' => DisciplineLetterTemplateSeeder::CODES[$c->decision_sanction] ?? throw ValidationException::withMessages(['purpose' => __('discipline.errors.letter_no_decision')]),
                'fields' => ['place', 'signatory_name', 'signatory_title', 'motivation']],
            'cancellation' => ['code' => DisciplineLetterTemplateSeeder::CODES['cancellation'], 'fields' => ['place', 'signatory_name', 'signatory_title', 'motivation']],
            default => throw ValidationException::withMessages(['purpose' => __('discipline.errors.letter_purpose')]),
        };
    }

    /** What can be prepared now for this case. @return list<string> */
    public function available(DisciplineCase $c): array
    {
        $s = DisciplineSanction::query()->where('case_id', $c->id)->first();
        $out = [];
        if ($c->status === DisciplineCase::STATUS_DRAFT && $c->path === 'interview' && ! $c->convocation_sent_on) {
            $out[] = 'convocation';
        }
        if ($c->decision_sanction && isset(DisciplineLetterTemplateSeeder::CODES[$c->decision_sanction])
            && (($c->status === DisciplineCase::STATUS_DRAFT && ! $s) || $s?->status === DisciplineSanction::STATUS_PRONOUNCED)
            && ($c->path === 'simplified' || $c->interview_held_on)) {
            $out[] = 'sanction';
        }
        if ($s && $s->status !== DisciplineSanction::STATUS_CANCELLED) {
            $out[] = 'cancellation';
        }

        return $out;
    }

    public function preview(DisciplineCase $c, Company $company, string $purpose, array $input): string
    {
        [$template, $vars] = $this->resolve($c, $company, $purpose, $input);

        return app(DocumentPdfGenerator::class)->renderHtml($template, $vars);
    }

    public function prepare(DisciplineCase $c, Company $company, string $purpose, array $input, int $actorId): DisciplineCaseDocument
    {
        $generated = null;
        try {
            return DB::transaction(function () use ($c, $company, $purpose, $input, $actorId, &$generated) {
                $c = DisciplineCase::query()->lockForUpdate()->findOrFail($c->id); // a double submit waits : never the same version twice
                [$template, , $extra] = $this->resolve($c, $company, $purpose, $input);
                $n = DisciplineCaseDocument::query()->where('case_id', $c->id)->where('kind', 'prepared_letter')->count() + 1;
                $generated = app(GenerateDocumentUseCase::class)->execute((int) $company->id, $template->code, 'employee', (int) $c->employee_id, $actorId,
                    extraMetadata: ['discipline_letter' => ['case_id' => $c->id, 'purpose' => $purpose, 'n' => $n]], extraVariables: $extra,
                    versionScope: "disc{$c->id}{$purpose}{$n}", vault: false, storagePurpose: \App\Core\Storage\StoragePurpose::SystemMandatory); // ADR-963 : procedural letter
                $disk = Storage::disk(config('documents.generated_disk', 'local'));
                $d = DisciplineCaseDocument::create(['company_id' => $c->company_id, 'case_id' => $c->id, 'kind' => 'prepared_letter', 'purpose' => $purpose, 'origin' => 'generated',
                    'generated_document_id' => $generated->id, 'path' => $generated->file_path, 'name' => __('discipline.letter_name.'.$purpose).' '.$n.'.pdf', 'mime' => 'application/pdf',
                    'size' => (int) $generated->file_size_bytes, 'sha256' => hash('sha256', (string) $disk->get($generated->file_path)), 'scan_engine' => null,
                    'template_code' => $template->code, 'template_version' => (int) $template->version,
                    'decision_version' => $purpose === 'sanction' ? (int) $c->decision_version : null, 'uploaded_by' => $actorId, 'created_at' => now()]);
                DisciplineCaseEvent::record($c, 'letter_prepared', $actorId, ['purpose' => $purpose, 'template' => $template->code, 'version' => (int) $template->version]);

                return $d;
            });
        } catch (\Throwable $e) {
            if ($generated) { // the PDF was written before the failure : never an orphan file
                Storage::disk(config('documents.generated_disk', 'local'))->delete($generated->file_path);
            }

            throw $e;
        }
    }

    /** The prepared letter usable now for this purpose (latest ; a sanction letter only for the current decision version). */
    public static function usable(DisciplineCase $c, string $purpose): ?DisciplineCaseDocument
    {
        $d = DisciplineCaseDocument::query()->where('case_id', $c->id)->where('kind', 'prepared_letter')->where('purpose', $purpose)->latest('id')->first();

        return $d && ($purpose !== 'sanction' || (int) $d->decision_version === (int) $c->decision_version) ? $d : null;
    }

    /** Record a prepared letter as THE notified / convocation / cancellation letter (a new row ; the prepared one stays). */
    public static function useAs(DisciplineCase $c, int $preparedId, string $purpose, string $kind, int $actorId): void
    {
        $p = self::usable($c, $purpose);
        if (! $p || (int) $p->id !== $preparedId) {
            throw ValidationException::withMessages(['letter' => __('discipline.errors.letter_outdated')]);
        }
        DisciplineCaseDocument::create(['company_id' => $c->company_id, 'case_id' => $c->id, 'kind' => $kind, 'purpose' => $purpose, 'origin' => 'generated',
            'generated_document_id' => $p->generated_document_id, 'path' => $p->path, 'name' => $p->name, 'mime' => $p->mime, 'size' => $p->size, 'sha256' => $p->sha256,
            'scan_engine' => null, 'template_code' => $p->template_code, 'template_version' => $p->template_version, 'decision_version' => $p->decision_version,
            'uploaded_by' => $actorId, 'created_at' => now()]);
    }

    /** @return array{0: \App\Core\Documents\DocumentTemplate, 1: array<string, string>, 2: array<string, string>} */
    private function resolve(DisciplineCase $c, Company $company, string $purpose, array $input): array
    {
        if (! in_array($purpose, $this->available($c), true)) {
            throw ValidationException::withMessages(['purpose' => __('discipline.errors.letter_not_now')]);
        }
        $spec = $this->spec($c, $purpose);
        $missing = array_values(array_filter($spec['fields'], fn ($f) => trim((string) ($input[$f] ?? '')) === ''));
        if ($missing) {
            throw ValidationException::withMessages(array_fill_keys($missing, __('discipline.errors.required')));
        }
        try {
            $template = DocumentTemplateResolver::resolve((int) $company->id, $spec['code']);
        } catch (\DomainException) {
            throw ValidationException::withMessages(['purpose' => __('discipline.errors.letter_no_template')]);
        }
        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($c->employee_id);
        $s = DisciplineSanction::query()->where('case_id', $c->id)->first();
        $fmt = fn (?string $d) => $d ? CarbonImmutable::parse($d)->locale('fr')->translatedFormat('j F Y') : '';
        $interviewOn = $purpose === 'convocation' ? (string) $input['interview_on'] : $c->interview_held_on?->toDateString();
        $extra = [
            'discipline.place' => trim((string) $input['place']),
            'discipline.letter_date_formatted' => $fmt(now()->toDateString()),
            'discipline.signatory_name' => trim((string) $input['signatory_name']),
            'discipline.signatory_title' => trim((string) $input['signatory_title']),
            'discipline.facts_text' => $this->factsText($c),
            'discipline.measure_label' => $s?->label ?? (collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->decision_sanction)['label'] ?? ''),
            'discipline.motivation' => trim((string) ($input['motivation'] ?? '')),
            'discipline.interview_date_formatted' => $fmt($interviewOn),
            'discipline.interview_time' => trim((string) ($input['interview_time'] ?? '')),
            'discipline.interview_place' => trim((string) ($input['interview_place'] ?? '')),
            'discipline.notified_date_formatted' => $fmt($s?->notified_on?->toDateString()),
        ];

        return [$template, array_merge(DocumentVariableResolver::resolve('employee', $employee, $company), $extra), $extra];
    }

    /** The facts as the employee was told them : date, nature, and the communicable summary of an incident — nothing internal. */
    private function factsText(DisciplineCase $c): string
    {
        return DisciplineFact::query()->where('company_id', $c->company_id)->where('procedure_id', $c->id)->orderBy('occurred_on')->get() // procedure_id stays after pronouncing
            ->map(function (DisciplineFact $f) use ($c) {
                $summary = $f->source_type === 'work_incident' ? WorkIncident::query()->where('company_id', $c->company_id)->where('id', $f->source_id)->value('employee_summary') : null;

                return CarbonImmutable::parse($f->occurred_on)->locale('fr')->translatedFormat('j F Y').' — '
                    .\App\Modules\Workforce\Discipline\Http\WorkIncidentController::natureLabel($f->nature).($summary ? ' : '.$summary : '');
            })->implode(' ; ');
    }
}
