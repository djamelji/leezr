<?php

namespace App\Modules\Platform\Jobdomains;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainCapabilities;
use App\Core\Jobdomains\Modernization\JobdomainPresetWorkspace;
use App\Modules\Workforce\Conventions\JobdomainReadiness;

/**
 * MF-4 — how far a trade is from ready, step by step, in the order a trade is built (identity, modules, activities and
 * populations, functions, employee file, contracts, work rules). Computed from the real configuration — the same
 * sources the studio's sections edit — so the catalogue card and the studio overview say the same thing. Only counts
 * and states : the wording is the interface's. « optional » counts as ready (a trade without specific populations runs
 * on the universal base).
 */
final class JobdomainStudioProgress
{
    public const STEPS = ['identity', 'modules', 'population', 'functions', 'file', 'contracts', 'rules'];

    /** prerequisites : without them a company of the trade starts without a usable setup ; the others are recommendations */
    public const REQUIRED = ['identity', 'modules', 'functions'];

    public function __construct(private JobdomainReadiness $readiness, private JobdomainFunctions $functions) {}

    /** @return array{steps: list<array{key: string, state: string, counts: array}>, done: int, total: int, readiness: array} */
    public function for(Jobdomain $jd, string $market = 'FR'): array
    {
        $r = $this->readiness->for($jd, $market);
        $f = $this->functions->show($jd);
        $caps = JobdomainCapabilities::for($jd->key);
        $requirements = JobdomainPresetWorkspace::state($jd)['requirements'] ?? [];

        $fns = collect($f['functions'] ?? []);
        $contracts = $fns->filter(fn ($x) => ($x['contract']['published_id'] ?? null) || ($x['contract']['published_version'] ?? null))->count();
        $conventions = collect($r['conventions'] ?? [])->where('found', true);
        $toReview = (int) $conventions->sum('to_review');
        $missing = array_values(array_filter(['description', 'sector'], fn ($k) => blank($jd->{$k})));
        $dimensions = count($caps['population']['dimensions'] ?? []);
        $acts = count($caps['act_presets'] ?? []);
        $activities = collect($caps['activities'] ?? [])->reject(fn ($a) => $a['module'] ?? false)->count(); // the trade's own, not the universal ones modules contribute

        $steps = [
            ['key' => 'identity', 'state' => $missing ? 'todo' : 'done', 'counts' => ['missing' => $missing, 'sector' => $jd->sector]],
            ['key' => 'modules', 'state' => ($r['modules']['start'] ?? []) ? 'done' : 'todo',
                'counts' => ['start' => count($r['modules']['start'] ?? []), 'compatible' => (int) ($r['modules']['compatible'] ?? 0)]],
            ['key' => 'population', 'state' => $dimensions || $acts || $activities ? 'done' : 'optional',
                'counts' => ['dimensions' => $dimensions, 'acts' => $acts, 'activities' => $activities]],
            ['key' => 'functions', 'state' => $fns->isEmpty() ? 'todo' : (($f['published_version'] ?? null) && ! ($f['draft'] ?? false) ? 'done' : 'draft'),
                'counts' => ['functions' => $fns->count(), 'published' => (bool) ($f['published_version'] ?? null)]],
            ['key' => 'file', 'state' => ($requirements['published'] ?? null) ? (($requirements['draft'] ?? null) ? 'draft' : 'done') : 'todo',
                'counts' => ['version' => $requirements['published']['version'] ?? null]],
            ['key' => 'contracts', 'state' => $fns->isEmpty() ? 'todo' : ($contracts === $fns->count() ? 'done' : ($contracts ? 'partial' : 'todo')),
                'counts' => ['published' => $contracts, 'functions' => $fns->count()]],
            ['key' => 'rules', 'state' => $conventions->isEmpty() ? 'todo' : ($toReview ? 'partial' : 'done'),
                'counts' => ['conventions' => $conventions->count(), 'to_review' => $toReview]],
        ];

        $steps = array_map(fn ($s) => $s + ['required' => in_array($s['key'], self::REQUIRED, true)], $steps);
        $ready = fn ($s) => in_array($s['state'], ['done', 'optional'], true);
        $required = array_filter($steps, fn ($s) => $s['required']);
        $prerequisites = count(array_filter($required, $ready)) === count($required);

        return [
            'steps' => $steps,
            'done' => count(array_filter($steps, $ready)),
            'total' => count($steps),
            'required' => ['done' => count(array_filter($required, $ready)), 'total' => count($required)],
            // configured ≠ sold : « ready » says companies can be set up ; offering it at signup stays a Platform decision
            'state' => ! $prerequisites ? 'incomplete' : (count(array_filter($steps, $ready)) === count($steps) ? 'complete' : 'ready'),
            'commercial' => ['active' => (bool) $jd->is_active, 'signup_available' => (bool) $jd->signup_available],
            'readiness' => $r['readiness'] ?? null,
        ];
    }
}
