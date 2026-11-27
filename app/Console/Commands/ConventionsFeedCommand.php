<?php

namespace App\Console\Commands;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\ActivityCorrespondenceBuilder;
use App\Modules\Workforce\Conventions\CompanyConventionEvidence;
use App\Modules\Workforce\Conventions\ConventionChangeAnalyzer;
use App\Modules\Workforce\Conventions\ConventionPresetCompiler;
use App\Modules\Workforce\Conventions\ConventionTextSync;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\CdtnAgreementDirectory;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Console\Command;

/**
 * ADR-916 — feeds the convention automation from official data, step by step (each step can run alone) :
 *   correspondences <jobdomain>  activity codes → conventions declared (registry, DSN) + official identity (CDTN)
 *   company <id>                 conventions the company declares (registry, from its SIRET)
 *   texts <idcc>                 official articles (KALI archive) → extraction → submission to the legal review
 *   impacts                      prepares the impacts of the open changes ; compile <idcc> refreshes the presets
 * Same switch as the sync (CONVENTIONS_SYNC_ENABLED) ; never registered in the global scheduler.
 */
class ConventionsFeedCommand extends Command
{
    protected $signature = 'conventions:feed {step : correspondences|company|texts|impacts|compile} {target?} {--market=FR} {--date=} {--limit=}';

    protected $description = 'Feed the convention automation from official sources (ADR-916)';

    public function handle(): int
    {
        if (! config('conventions.sync.enabled')) {
            $this->error('Convention automation is disabled here (CONVENTIONS_SYNC_ENABLED).');

            return self::FAILURE;
        }
        $market = (string) $this->option('market');
        $out = match ($this->argument('step')) {
            'correspondences' => app(ActivityCorrespondenceBuilder::class)->build(Jobdomain::where('key', $this->argument('target'))->firstOrFail(), $market,
                (int) config('conventions.correspondence.pages', 4), (float) config('conventions.correspondence.min_share', 0.1), (int) config('conventions.correspondence.min_sample', 20)),
            'company' => CompanyConventionEvidence::refreshFor(Company::findOrFail((int) $this->argument('target')), app(CompanyRegistry::class), app(CdtnAgreementDirectory::class)),
            'texts' => $this->texts($market),
            'impacts' => ['impacts_prepared' => app(ConventionChangeAnalyzer::class)->analyseOpen()],
            'compile' => app(ConventionPresetCompiler::class)->compile($this->convention($market)),
            default => ['error' => 'unknown step'],
        };
        $this->line(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return isset($out['error']) || ($out['status'] ?? 'ok') === 'refused' ? self::FAILURE : self::SUCCESS;
    }

    private function texts(string $market): array
    {
        $cc = $this->convention($market);
        $reader = new KaliArchiveReader((string) config('conventions.kali_archive'));
        $import = app(ConventionTextSync::class)->run($cc, $reader, $this->option('date') ?: now()->toDateString());
        if (($import['status'] ?? null) !== 'succeeded') {
            return $import;
        }

        return ['import' => $import, 'extraction' => app(ProvisionExtractionService::class)->extract($cc, $this->option('limit') ? (int) $this->option('limit') : null)];
    }

    private function convention(string $market): ConventionCollective
    {
        $cc = \App\Modules\Workforce\Conventions\ConventionCatalogue::find((string) $this->argument('target'), $market);
        abort_unless($cc !== null, 404, 'Unknown convention');

        return $cc;
    }
}
