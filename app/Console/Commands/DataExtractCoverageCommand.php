<?php

namespace App\Console\Commands;

use App\Core\DataExtract\CoverageInventory;
use Illuminate\Console\Command;

/**
 * ADR-966 / P1c-4 — coverage of the Company archive measured on the real schema (read-only) : structures by status, columns
 * by decision, technical coverage and effective accessibility counted separately. --json for a machine-readable report.
 */
class DataExtractCoverageCommand extends Command
{
    protected $signature = 'data-extract:coverage {--json : machine-readable report} {--table= : the columns of one structure}';

    protected $description = 'Measure the coverage of the Company data archive (structures and columns, from the real schema)';

    public function handle(): int
    {
        if ($table = $this->option('table')) {
            $this->table(['column', 'decision', 'why'], collect(CoverageInventory::columns($table))->map(fn ($d, $c) => [$c, $d['decision'], mb_substr($d['why'], 0, 120)])->values()->all());

            return self::SUCCESS;
        }
        $report = CoverageInventory::report();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->table(['structures', 'count'], collect($report['structures'])->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->table(['columns of covered structures', 'count'], collect($report['columns'])->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->line(sprintf('Universe : %d structures — company data (not definitive) : %d', $report['universe'], $report['company_data']));
        $this->line(sprintf('Technical coverage : %d / %d = %.1f %%', $report['technical'], $report['company_data'], $report['technical_rate']));
        $this->line(sprintf('Effective accessibility (default archive) : %d / %d = %.1f %%', $report['accessible'], $report['company_data'], $report['accessible_rate']));
        foreach ($report['partial'] as $t => $cols) {
            $this->warn("partial : $t — ".implode(', ', $cols));
        }

        return self::SUCCESS;
    }
}
