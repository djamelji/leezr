<?php

namespace App\Console\Commands;

use App\Core\Documents\Scanning\FileScannerManager;
use App\Core\Documents\Scanning\SimulatedScanner;
use Illuminate\Console\Command;

/**
 * RC (doc 40) — deployment prerequisite for receipts and onboarding files : proves the CONFIGURED antivirus engine
 * answers « clean » for a harmless file and « infected » for the standard EICAR test string. Writes two temporary
 * files only (deleted). Exit 0 only when both verdicts are right ; the engine name says whether it is real or simulated.
 */
class DocumentsScannerCheckCommand extends Command
{
    protected $signature = 'documents:scanner-check';

    protected $description = 'Check the configured antivirus engine (clean file → clean, EICAR → infected)';

    public function handle(): int
    {
        $scanner = FileScannerManager::driver();
        $clean = tempnam(sys_get_temp_dir(), 'lzr-scan-');
        $eicar = tempnam(sys_get_temp_dir(), 'lzr-scan-');
        file_put_contents($clean, "%PDF-1.4\n% Leezr scanner check\n%%EOF\n");
        file_put_contents($eicar, SimulatedScanner::EICAR);
        try {
            $a = $scanner->scan($clean);
            $b = $scanner->scan($eicar);
        } finally {
            @unlink($clean);
            @unlink($eicar);
        }
        $this->line(sprintf('engine: %s (%s)', $a->engine, $a->engine === 'simulated' ? 'SIMULATED — not a real analysis' : ($a->engine === 'none' ? 'NONE — receipts and onboarding files are unavailable' : 'real engine')));
        $this->line("harmless file → {$a->verdict}".($a->detail ? " ({$a->detail})" : ''));
        $this->line("EICAR test file → {$b->verdict}".($b->detail ? " ({$b->detail})" : ''));
        $ok = $a->isClean() && $b->verdict === 'infected';
        $ok ? $this->info('OK — the engine answers correctly.') : $this->error('FAILED — files must not be accepted with this engine.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
