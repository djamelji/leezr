<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ADR-910 R7 (GA-29) — a Workforce refusal shown to a person is a translation key (French and English), never an English
 * sentence coded in the domain : no `DomainException` with an English literal in Workforce ; every key exists in both
 * languages with the same placeholders.
 */
class WfR7MessagesInvariantTest extends TestCase
{
    /** technical validations of inputs no screen sends (invalid enum values), left as programmer messages */
    private const TECHNICAL = ['Invalid location type', 'Invalid source', 'Invalid subject type', 'Invalid break type', 'Unsupported composition schema_version',
        'Redo not supported for type', 'An active template already exists for code', "' must be one of "];

    /** French refusals already written for people (left as they are ; they are not English) */
    private const FRENCH = ['Statut juridique', 'Cible ', 'Fichier ', 'Trop de ', 'Action groupée', 'Seul un', 'Un modèle'];

    public function test_no_english_literal_refusal_in_workforce_and_keys_exist_in_both_languages(): void
    {
        $offenders = [];
        foreach (['app/Modules/Workforce', 'app/Core/Workforce'] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root))) as $f) {
                if (! str_ends_with($f->getFilename(), '.php')) {
                    continue;
                }
                preg_match_all('/throw new \\\\?DomainException\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', file_get_contents($f->getPathname()), $m);
                foreach ($m[2] as $text) {
                    $technical = collect(self::TECHNICAL)->contains(fn ($t) => str_contains($text, $t)) || collect(self::FRENCH)->contains(fn ($t) => str_starts_with($text, $t));
                    if (! $technical && preg_match('/^[\'{$]*[A-Z][a-z]+ [a-z]/', $text) && ! preg_match('/[éèàùçêâîô]/u', $text)) {
                        $offenders[] = $f->getFilename().': '.$text;
                    }
                }
            }
        }
        $this->assertSame([], $offenders, 'English literal refusals in Workforce');

        $en = require lang_path('en/workforce_errors.php');
        $fr = require lang_path('fr/workforce_errors.php');
        $this->assertSame(array_keys($en), array_keys($fr) === array_keys($en) ? array_keys($en) : array_keys($fr));
        foreach ($en as $k => $v) {
            preg_match_all('/:p\d/', $v, $a);
            preg_match_all('/:p\d/', $fr[$k] ?? '', $b);
            $this->assertEqualsCanonicalizing($a[0], $b[0], "placeholders of $k");
        }
    }
}
