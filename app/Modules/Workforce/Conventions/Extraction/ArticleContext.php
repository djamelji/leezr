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

    /** ADR-927 — sub-sectors named by a text's title (never guessed from a body) : canonical label => pattern */
    public const SECTORS = ['prestations logistiques' => '/prestations logistiques/iu', 'transport de déménagement' => '/déménagement/iu', 'transport sanitaire' => '/transport sanitaire|ambulanc/iu',
        'transport de fonds et valeurs' => '/fonds et valeurs/iu', 'transport de voyageurs' => '/voyageurs/iu', 'transport de marchandises' => '/marchandises/iu'];

    /** ADR-927 — the sub-sector an article's TEXT is limited to (its title), or null : one only, else none (ambiguous) */
    public static function sector(ConventionArticle $a): ?array
    {
        $hits = collect(self::SECTORS)->filter(fn ($re) => preg_match($re, (string) $a->text_title))->keys();

        return $hits->count() === 1 ? ['label' => $hits->first(), 'slug' => self::slugOf($hits->first())] : null;
    }

    /** ADR-927 — overseas territories named by a title (Market subdivision keys, ISO 3166-2 style) */
    public const TERRITORIES = ['FR-RE' => '/la réunion/iu', 'FR-MQ' => '/martinique/iu', 'FR-GP' => '/guadeloupe/iu', 'FR-GF' => '/guyane/iu', 'FR-YT' => '/mayotte/iu'];

    public static function territory(ConventionArticle $a): ?string
    {
        $hits = collect(self::TERRITORIES)->filter(fn ($re) => preg_match($re, (string) $a->text_title))->keys();

        return $hits->count() === 1 ? $hits->first() : null;
    }

    /** ADR-927 — work model / time basis a text is limited to (its title) : « Forfait annuel en jours », « temps partiel » */
    public static function workPopulation(ConventionArticle $a): array
    {
        $title = (string) $a->text_title;

        return array_filter([
            'work_models' => preg_match('/forfaits? (annuels? )?en jours/iu', $title) ? ['forfait_jours'] : (preg_match('/forfaits? (annuels? )?en heures/iu', $title) ? ['forfait_heures'] : null),
            'time_bases' => preg_match('/temps partiel/iu', $title) ? ['part_time'] : null,
        ]);
    }

    /** ADR-927 — driving / sedentary staff, from the article's title or headings (the text is limited to them) */
    public static function staffGroup(ConventionArticle $a): ?string
    {
        $where = (string) $a->text_title.' '.implode(' ', (array) $a->section_path);
        $roulant = (bool) preg_match('/personnels? roulants?|personnel roulant|conducteurs?/iu', $where);
        $sedentaire = (bool) preg_match('/sédentaires?/iu', $where);

        return ($roulant xor $sedentaire) ? ($roulant ? 'roulant' : 'sedentaire') : null;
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
        return \App\Core\Workforce\Conventions\ConventionPopulation::scopeSlug($label); // ADR-927 : one slug for every reader
    }
}
