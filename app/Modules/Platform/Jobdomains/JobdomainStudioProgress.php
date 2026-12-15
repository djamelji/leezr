<?php

namespace App\Modules\Platform\Jobdomains;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainCapabilities;
use App\Core\Jobdomains\Modernization\JobdomainPresetWorkspace;
use App\Modules\Workforce\Conventions\JobdomainReadiness;

/**
 * MF-4 — how far a trade is from ready, step by step, in the order a trade is built (identity, modules, activities and
 * populations, roles of the trade — MF-5 : job function, access and contracts of each role in ONE step —, employee file,
 * work rules). Computed from the real configuration — the same
 * sources the studio's sections edit — so the catalogue card and the studio overview say the same thing. Only counts
 * and states : the wording is the interface's. « optional » counts as ready (a trade without specific populations runs
 * on the universal base).
 */
final class JobdomainStudioProgress
{
    public const STEPS = ['identity', 'modules', 'population', 'roles', 'file', 'rules'];

    /** prerequisites : without them a company of the trade starts without a usable setup ; the others are recommendations */
    public const REQUIRED = ['identity', 'modules', 'roles'];

    public function __construct(private JobdomainReadiness $readiness, private JobdomainFunctions $functions, private JobdomainRoles $roles) {}

    /** @return array{steps: list<array{key: string, state: string, counts: array}>, done: int, total: int, readiness: array} */
    public function for(Jobdomain $jd, string $market = 'FR'): array
    {
        $r = $this->readiness->for($jd, $market);
        $f = $this->functions->show($jd);
        $caps = JobdomainCapabilities::for($jd->key);
        $requirements = JobdomainPresetWorkspace::state($jd)['requirements'] ?? [];

        $roles = collect($this->roles->list($jd)['roles']);
        $professional = $roles->where('kind', 'professional');
        $withJob = $professional->filter(fn ($x) => $x['function'] !== null);
        $toComplete = $roles->filter(fn ($x) => $x['missing'] !== [])->count();
        $covered = $withJob->filter(fn ($x) => collect($x['contracts'])->contains(fn ($c) => $c['is_active']))->count();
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
            // a trade needs at least one professional role with its job function ; every role complete (access confirmed, a
            // contract for each job) and published makes the step done
            ['key' => 'roles', 'state' => match (true) {
                $withJob->isEmpty() => 'todo',
                ! ($f['published_version'] ?? null) || ($f['draft'] ?? false) => 'draft',
                $toComplete > 0 => 'partial',
                default => 'done',
            }, 'counts' => ['roles' => $roles->count(), 'professional' => $professional->count(), 'administrative' => $roles->where('kind', 'administrative')->count(),
                'to_complete' => $toComplete, 'contracts' => $covered, 'jobs' => $withJob->count(), 'published' => (bool) ($f['published_version'] ?? null)]],
            ['key' => 'file', 'state' => ($requirements['published'] ?? null) ? (($requirements['draft'] ?? null) ? 'draft' : 'done') : 'todo',
                'counts' => ['version' => $requirements['published']['version'] ?? null]],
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
