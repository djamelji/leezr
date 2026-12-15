<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * MF-4 (C5 / C6) — Architecture guard : the universal code names no trade and writes no sector value. A trade's
 * population values, act presets and activities are its declared capabilities (JobdomainCapabilities : sector data in
 * the module owning the sector, Platform overlay in jobdomains.capabilities).
 *
 * Allowed, with the reason :
 *   - the LEGAL referential reads what the conventions' provisions target (their vocabulary is the convention's, not the
 *     trade's) : PopulationInference (deduction from the convention's classification), ArticleContext (extraction of the
 *     official text), ReferenceConfiguration (the market's equivalence regime) ;
 *   - PlanningComplianceEngine : the road-crew derogating regime (U-05), still to become data on a population value —
 *     out of MF-4 part 1, listed so that no NEW file may join it.
 * Not scanned yet : the code trade's key itself (FieldDefinitionCatalog `required_by_jobdomains` names it — the catalogue's
 * mandatory rules are their own lot).
 */
class Mf4SectorLiteralsArchitectureTest extends TestCase
{
    private const ALLOWED = [
        'app/Core/Workforce/Conventions/PopulationInference.php',
        'app/Modules/Workforce/Conventions/Extraction/ArticleContext.php',
        'app/Modules/Workforce/Conventions/ReferenceConfiguration.php',
        'app/Modules/Workforce/Planning/Compliance/PlanningComplianceEngine.php',
    ];

    private const LITERAL = "/'(roulant|sedentaire|grand_routier|courte_distance|restauration|coiffure)'|in:roulant/";

    public function test_universal_code_names_no_trade_and_no_sector_value(): void
    {
        $offenders = [];
        $finder = (new Finder)->files()->name('*.php')->in(array_map('base_path', ['app/Core', 'app/Modules/Workforce', 'app/Modules/Dashboard', 'app/Modules/Platform']));
        foreach ($finder as $file) {
            $rel = str_replace(base_path().'/', '', $file->getRealPath());
            if (in_array($rel, self::ALLOWED, true) || $rel === 'app/Core/Jobdomains/JobdomainRegistry.php') { // the registry holds the code trades' definitions
                continue;
            }
            foreach (preg_split('/\R/', $file->getContents()) as $n => $line) {
                if (preg_match(self::LITERAL, $line)) {
                    $offenders[] = "$rel:".($n + 1).' '.trim(mb_substr($line, 0, 120));
                }
            }
        }
        $this->assertSame([], $offenders, "Sector literals in universal code (declare them as the trade's capabilities):\n".implode("\n", $offenders));
    }

    public function test_workforce_does_not_depend_on_the_logistics_module(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->name('*.php')->in(base_path('app/Modules/Workforce')) as $file) {
            if (str_contains($file->getContents(), 'App\\Modules\\Logistics')) {
                $offenders[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $offenders);
    }

    public function test_the_act_presets_keyed_by_trade_are_gone(): void
    {
        $this->assertFileDoesNotExist(base_path('app/Modules/Workforce/Acts/ActPresets.php'));
    }
}
