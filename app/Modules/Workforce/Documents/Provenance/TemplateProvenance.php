<?php

namespace App\Modules\Workforce\Documents\Provenance;

/**
 * ADR-966.22 — what a generated document may contain, derived automatically from the variables its template version
 * actually uses (never from a user's choice, never from the rendered text). Each variable namespace is classified by the
 * domain that owns the data ; a document inherits the restrictions of every domain whose variables it renders
 * (cumulative). A variable of no known namespace is not ordinary : the document is « unknown » (refused at extraction,
 * treated as pay-bearing in the application).
 *
 * The classification is frozen on the generated document (metadata `provenance`) : a later edit of the template never
 * declassifies documents already produced. A document produced before this record is classified from the template
 * version it references — when that version is still the one it was rendered from ; otherwise it is unknown.
 */
final class TemplateProvenance
{
    public const VERSION = 1;

    /** namespace → the datasets whose restrictions the document inherits ; [] : ordinary data (company identity, dates) */
    public const NAMESPACES = [
        'company' => [],
        'today' => [],
        'today_formatted' => [],
        'resolver_version' => [],
        'employee' => ['workforce:hr_details'],
        'function' => ['workforce:hr_details'],
        'contract' => ['workforce:hr_details'],
        'exit' => ['workforce:hr_details'],
        'amendment' => ['workforce_contract:compensation'], // its changes may be the pay (ADR-885)
        'compensation' => ['workforce_contract:compensation'],
        'payroll' => ['workforce_payroll:payroll'],
        'payrollLine' => ['workforce_payroll:payroll'],
        'calculation' => ['workforce_payroll:payroll'],
        'ytd' => ['workforce_payroll:payroll'],
        'bulletin_group' => ['workforce_payroll:payroll'],
        'settlement' => ['workforce:exit_pay'],
        'leave' => ['workforce_leave:leave_requests'],
        'discipline' => ['workforce_discipline:discipline'],
    ];

    /** variables of an otherwise ordinary namespace that carry pay (key, or prefix ending with « . ») → their datasets */
    public const PAY_KEYS = [
        'exit.net_paid' => ['workforce:exit_pay'],
        'exit.salaries_text' => ['workforce:exit_pay'],
        'exit.indemnities_text' => ['workforce:exit_pay'],
        'exit.sum_total' => ['workforce:exit_pay'],
        'exit.sum.' => ['workforce:exit_pay'],
    ];

    /** namespaces that carry pay : the document needs workforce.compensation_read in the application */
    public const PAY = ['amendment', 'compensation', 'payroll', 'payrollLine', 'calculation', 'ytd', 'bulletin_group', 'settlement'];

    /** @return list<string> the variable keys a template version renders (substitutions and conditional clauses) */
    public static function usedVariables(object $template): array
    {
        $html = ($template->header_html ?? '').' '.($template->body_html ?? '').' '.($template->footer_html ?? '');
        preg_match_all('/\{\{\s*([\w.]+)\s*\}\}/', $html, $plain);
        preg_match_all('/\{\{#if\s+!?\s*([\w.]+)/', $html, $conditions);

        return array_values(array_unique(array_diff([...$plain[1], ...$conditions[1]], ['else'])));
    }

    /** @param list<string> $keys @return array{version: int, datasets: list<string>, pay: bool, discipline: bool, unknown: list<string>} */
    public static function classify(array $keys): array
    {
        $datasets = [];
        $unknown = [];
        $pay = false;
        foreach ($keys as $key) {
            $ns = explode('.', $key, 2)[0];
            if (! array_key_exists($ns, self::NAMESPACES)) {
                $unknown[] = $key;

                continue;
            }
            $datasets = [...$datasets, ...self::NAMESPACES[$ns]];
            $pay = $pay || in_array($ns, self::PAY, true);
            foreach (self::PAY_KEYS as $payKey => $payDatasets) {
                if ($key === $payKey || (str_ends_with($payKey, '.') && str_starts_with($key, $payKey))) {
                    $datasets = [...$datasets, ...$payDatasets];
                    $pay = true;
                }
            }
        }
        $datasets = array_values(array_unique($datasets));
        sort($datasets);

        return ['version' => self::VERSION, 'datasets' => $datasets, 'pay' => $pay,
            'discipline' => in_array('workforce_discipline:discipline', $datasets, true), 'unknown' => array_values(array_unique($unknown))];
    }

    public static function ofTemplate(object $template): array
    {
        return self::classify(self::usedVariables($template));
    }

    /**
     * The provenance of a generated document : frozen at generation ; else its template version, when it is the one the
     * document was rendered from ; else null (cannot be proven).
     *
     * @param  object  $document  a GeneratedDocument or a generated_documents row
     * @param  array<int, object>|null  $templates  preloaded template rows by id (batch callers)
     */
    public static function of(object $document, ?array $templates = null): ?array
    {
        $meta = is_string($document->metadata ?? null) ? json_decode($document->metadata, true) : (array) ($document->metadata ?? []);
        if (isset($meta['provenance']['datasets'])) {
            return $meta['provenance'];
        }
        $template = $templates !== null ? ($templates[$document->document_template_id] ?? null)
            : \Illuminate\Support\Facades\DB::table('document_templates')->where('id', $document->document_template_id)->first(['id', 'version', 'header_html', 'body_html', 'footer_html']);
        if ($template === null || (int) $template->version !== (int) $document->template_version) {
            return null;
        }

        return self::ofTemplate($template);
    }

    /** a document whose content cannot be shown ordinary : unknown provenance or an unknown variable */
    public static function isUnknown(?array $provenance): bool
    {
        return $provenance === null || $provenance['unknown'] !== [];
    }
}
