<?php

namespace Tests\Unit;

use App\Core\Exports\CsvCell;
use PHPUnit\Framework\TestCase;

/** ADR-964.5 — CSV formula injection guard, and every CSV export of the application goes through it. */
class CsvCellTest extends TestCase
{
    public function test_a_formula_is_shown_as_text_and_data_is_kept(): void
    {
        foreach (['=1+1', '+HYPERLINK("http://x","y")', '-cmd|calc', '@SUM(A1)', "\t=1"] as $formula) {
            $this->assertSame("'".$formula, CsvCell::safe($formula), $formula);
        }
        foreach (['Dupont', '-10.5', '-1,5', '+33 6 12 34 56 78', '(01) 23 45', '-', '', '2026-12-11', 'Jean-Pierre'] as $data) {
            $this->assertSame($data, CsvCell::safe($data), $data);
        }
        $this->assertSame(-3, CsvCell::safe(-3));
        $this->assertNull(CsvCell::safe(null));
        $this->assertSame(['Dupont', "'=1"], CsvCell::row(['Dupont', '=1']));
    }

    public function test_every_csv_export_of_the_application_uses_the_guard(): void
    {
        $root = dirname(__DIR__, 2).'/app';
        $missing = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $f) {
            if ($f->getExtension() !== 'php' || str_ends_with($f->getPathname(), 'Exports/CsvCell.php')) {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            if (str_contains($src, 'fputcsv(') && ! str_contains($src, 'CsvCell::')) {
                $missing[] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
        $this->assertSame([], $missing);
    }
}
