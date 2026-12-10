<?php

namespace App\Modules\Workforce\Documents;

use App\Core\Documents\Services\DocumentVariableResolver;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Database\Seeders\ExitDocumentTemplateSeeder;

/**
 * ADR-962.85 (D7) — the document families a company may customise from the settings of their module, each with its
 * codes, its CLOSED list of variables (common employee / company ones + its own), its permission and its module.
 * Contracts keep their own editor (ADR-647) : not a family here.
 */
final class TemplateFamilies
{
    private const DISCIPLINE = ['discipline.facts_text', 'discipline.interview_date_formatted', 'discipline.interview_place', 'discipline.interview_time',
        'discipline.letter_date_formatted', 'discipline.measure_label', 'discipline.motivation', 'discipline.notified_date_formatted', 'discipline.place',
        'discipline.signatory_name', 'discipline.signatory_title'];

    private const EXIT = ['exit.contract_type_label', 'exit.denunciation_months', 'exit.electronic_from_headcount', 'exit.electronic_required', 'exit.end_kind_label',
        'exit.entry_date_formatted', 'exit.exit_date_formatted', 'exit.indemnities_text', 'exit.issue_date_formatted', 'exit.jobs_text', 'exit.last_worked_day_formatted',
        'exit.net_paid', 'exit.notice_text', 'exit.payment_date_formatted', 'exit.place', 'exit.salaries_text', 'exit.sum_total', 'exit.sum.*'];

    /** @return array{codes: list<string>, variables: list<string>, permission: string, module: string}|null */
    public static function get(string $family): ?array
    {
        return match ($family) {
            'discipline' => ['codes' => array_values(DisciplineLetterTemplateSeeder::CODES), 'variables' => self::DISCIPLINE,
                'permission' => 'workforce_discipline.settings', 'module' => 'workforce_discipline'],
            'exit' => ['codes' => array_values(ExitDocumentTemplateSeeder::CODES), 'variables' => self::EXIT,
                'permission' => 'workforce.manage', 'module' => 'workforce'],
            default => null,
        };
    }

    /** @return list<string> the closed list : the family's own variables + the common employee / company ones */
    public static function allowed(string $family): array
    {
        $common = array_column(DocumentVariableResolver::availableVariables('employee'), 'key');

        return array_values(array_unique(array_merge($common, self::get($family)['variables'] ?? [])));
    }

    /** @return array<string, string> variable → label shown in the editor palette and the preview */
    public static function labels(string $family): array
    {
        $common = array_column(DocumentVariableResolver::availableVariables('employee'), 'label', 'key');
        $out = [];
        foreach (self::allowed($family) as $key) {
            $tr = 'documents.template_variables.'.str_replace('.', '_', rtrim($key, '.*'));
            $out[$key] = __($tr) !== $tr ? __($tr) : ($common[$key] ?? $key);
        }

        return $out;
    }
}
