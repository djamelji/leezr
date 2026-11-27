<?php

namespace App\Modules\Workforce\Conventions\Extraction;

use App\Modules\Workforce\Conventions\ConventionArticle;

/**
 * ADR-916 — what an article's place in the convention says about who and what it covers :
 *  - the professional category (annex « Ouvriers », « Employés », « Techniciens et agents de maîtrise », « Ingénieurs et
 *    cadres », or the heading of a wage table) ;
 *  - the sub-sector a wage agreement is limited to (« (transport de déménagement) », « (… prestations logistiques) »).
 */
final class ArticleContext
{
    public const CATEGORIES = ['ouvrier' => 'Ouvriers', 'employe' => 'Employés', 'tam' => 'Techniciens et agents de maîtrise', 'cadre' => 'Ingénieurs et cadres'];

    public static function category(ConventionArticle $a, ?string $hint = null): ?string
    {
        return $hint ?? SalaryTableParser::population((string) $a->text_title)
            ?? collect((array) $a->section_path)->map(fn ($s) => SalaryTableParser::population((string) $s))->filter()->first();
    }

    /** @return array{label: string, slug: string}|null */
    public static function scope(ConventionArticle $a): ?array
    {
        if (! preg_match('/\(([^()]{4,})\)\s*$/u', (string) $a->text_title, $m)) {
            return null;
        }
        $label = trim($m[1]);

        return ['label' => $label, 'slug' => self::slugOf($label)];
    }

    /** ADR-918 — the stable key of a sub-sector label (the same on the provision's annex and on the company) */
    public static function slugOf(string $label): string
    {
        return mb_substr(ProvisionExtractors::slug(preg_replace("/^(entreprises?|activités?) (exerçant des activités de |de |d')?/iu", '', trim($label))), 0, 48);
    }
}
