<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Audit\AuditLogger;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainComposition;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;

/**
 * ADR-921 — a trade prepares itself (on creation, and again on request) from official sources, reusing ADR-915/916/918 :
 *  1. activity codes   : official registry, companies found for the trade's words (INDEX, never a proof) ;
 *  2. conventions      : observed in the declarations of companies with those codes (ActivityCorrespondenceBuilder) ;
 *  3. texts            : official texts of the candidate conventions (KALI archive), hashed ;
 *  4. provisions       : extracted and SUBMITTED to the legal review (never applied before validation) ;
 *  5. modules          : the horizontal HR modules proposed (dependencies completed by the composition engine) ;
 *  6. presets          : convention presets compiled from VALIDATED provisions ; missing trade families reported.
 * Every step is recorded (status, counts, reason) on one run ; an unavailable source is an exception, never a guess.
 * Nothing already set by the Platform is overwritten (codes, composition, links).
 */
final class JobdomainAutoPreparation
{
    public const START_MODULES = ['workforce'];

    public const RECOMMENDED_MODULES = ['workforce_leave', 'workforce_planning', 'workforce_documents'];

    public function __construct(private readonly ConventionDiscovery $discovery, private readonly ActivityCorrespondenceBuilder $correspondence) {}

    public function run(Jobdomain $jd, string $market = 'FR', ?int $actorId = null): ConventionSyncRun
    {
        if (! app()->runningInConsole()) { // a web request limit : in the console (workers, tests) it would arm a deadline for the WHOLE process
            @set_time_limit(300);
        }
        $run = ConventionSyncRun::create(['source' => mb_substr('prepare:'.$jd->key, 0, 40), 'market_key' => $market, 'status' => 'running', 'started_at' => now()]);
        $registry = (bool) config('conventions.registry.enabled');
        $steps = [];

        // 1 — activity codes (kept when the Platform already set them)
        $codes = (array) (($jd->activity_codes ?? [])[$market] ?? []);
        if ($codes !== []) {
            $steps['codes'] = ['status' => 'kept', 'codes' => $codes];
        } elseif (! $registry) {
            $steps['codes'] = ['status' => 'unavailable', 'reason' => 'registry_disabled'];
        } else {
            $found = app(CompanyRegistry::class)->activityCodesFor(trim($jd->label.' '.($jd->sector ?? '')));
            $codes = array_slice(array_keys($found['codes']), 0, 5);
            if ($codes !== []) {
                $jd->update(['activity_codes' => array_merge((array) ($jd->activity_codes ?? []), [$market => $codes])]);
            }
            $steps['codes'] = ['status' => $codes ? 'found' : 'none', 'codes' => $codes, 'sample' => $found['sample'], 'evidence' => $found['codes']];
        }

        // 2 — conventions observed for those codes (indices with their share)
        if ($codes === []) {
            $steps['conventions'] = ['status' => 'skipped', 'reason' => 'no_activity_code'];
        } elseif (! $registry) {
            $steps['conventions'] = ['status' => 'unavailable', 'reason' => 'registry_disabled'];
        } else {
            try {
                $out = $this->correspondence->build($jd->fresh(), $market, (int) config('conventions.correspondence.pages', 4), (float) config('conventions.correspondence.min_share', 0.1), (int) config('conventions.correspondence.min_sample', 20));
                $steps['conventions'] = ['status' => $out['status'] ?? 'succeeded', 'run' => $out['run'] ?? null];
            } catch (\Throwable $e) {
                $steps['conventions'] = ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)];
            }
        }
        $candidates = collect($this->discovery->forJobdomain($jd->fresh(), $market))->filter(fn ($c) => Sources\ConventionIdcc::isConvention((string) $c['idcc']));
        $steps['conventions']['found'] = $candidates->map(fn ($c) => ['id' => $c['id'], 'idcc' => $c['idcc'], 'name' => $c['name'], 'origins' => $c['origins']])->values()->all();

        // 3 / 4 — official texts and provisions submitted to the legal review
        $archive = config('conventions.kali_archive') ? new KaliArchiveReader((string) config('conventions.kali_archive')) : null;
        if (! $archive || ! $archive->available()) {
            $steps['texts'] = ['status' => 'unavailable', 'reason' => 'no_official_text_archive'];
        } else {
            $t = ['conventions' => 0, 'articles' => 0, 'submitted' => 0];
            foreach ($candidates as $c) {
                $cc = ConventionCollective::find($c['id']);
                $r = $cc ? app(ConventionTextSync::class)->run($cc, $archive, now()->toDateString()) : ['status' => 'refused'];
                if (($r['status'] ?? null) === 'succeeded') {
                    $t['conventions']++;
                    $t['articles'] += (int) ($r['articles'] ?? 0);
                    $t['submitted'] += (int) (app(ProvisionExtractionService::class)->extract($cc)['submitted'] ?? 0);
                }
            }
            $steps['texts'] = ['status' => 'succeeded'] + $t;
        }

        // 5 — modules : proposed only when the Platform has not composed the trade yet
        $composition = JobdomainComposition::describe($jd->fresh());
        if ((array) $jd->default_modules !== [] || (array) ($jd->recommended_modules ?? []) !== []) {
            $steps['modules'] = ['status' => 'kept', 'start' => (array) $jd->default_modules, 'recommended' => (array) ($jd->recommended_modules ?? [])];
        } else {
            $compatible = collect($composition['modules'] ?? [])->where('compatible', true)->pluck('key')->all();
            $res = JobdomainComposition::save($jd, ['compatible' => $compatible, 'start' => array_values(array_intersect(self::START_MODULES, $compatible)),
                'recommended' => array_values(array_intersect(self::RECOMMENDED_MODULES, $compatible))], $actorId);
            $steps['modules'] = ['status' => 'prepared', 'start' => (array) $jd->fresh()->default_modules, 'recommended' => (array) ($jd->fresh()->recommended_modules ?? []), 'added' => $res['added'] ?? []];
        }

        // 6 — presets : convention presets compiled from validated provisions ; trade families reported when missing
        $compiled = 0;
        foreach ($candidates as $c) {
            $cc = ConventionCollective::find($c['id']);
            $compiled += $cc ? (int) (app(ConventionPresetCompiler::class)->compile($cc)['snapshots'] ?? 0) : 0;
        }
        $linked = \App\Core\Presets\JobdomainPresetLink::query()->where('jobdomain_key', $jd->key)->where('condition_key', '')->pluck('kind')->unique()->values()->all();
        $steps['presets'] = ['status' => 'prepared', 'convention_snapshots' => $compiled, 'trade_families' => $linked,
            'missing_families' => array_values(array_diff(['catalog', 'rbac', 'organization', 'requirements', 'planning'], $linked))];

        $failed = collect($steps)->contains(fn ($s) => ($s['status'] ?? null) === 'failed');
        $run->update(['status' => $failed ? 'failed' : 'succeeded', 'stats' => ['jobdomain' => $jd->key] + $steps, 'finished_at' => now()]);
        app(AuditLogger::class)->logPlatform('jobdomain.auto_prepared', 'jobdomain', $jd->key, ['metadata' => ['run' => $run->id, 'market' => $market,
            'steps' => collect($steps)->map(fn ($s) => $s['status'] ?? null)->all()]]);

        return $run;
    }

    public static function lastRun(Jobdomain $jd): ?ConventionSyncRun
    {
        return ConventionSyncRun::query()->where('source', mb_substr('prepare:'.$jd->key, 0, 40))->latest('id')->first();
    }
}
