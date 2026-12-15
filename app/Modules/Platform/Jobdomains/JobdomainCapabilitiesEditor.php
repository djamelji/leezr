<?php

namespace App\Modules\Platform\Jobdomains;

use App\Core\Audit\AuditLogger;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainCapabilities;
use Illuminate\Validation\ValidationException;

/**
 * MF-4 — Platform › trade › « Activités et populations » : the trade's declared capabilities (code defaults, the
 * administered overlay, the result) and their edition. A block sent replaces the code block ; `null` restores it.
 */
final class JobdomainCapabilitiesEditor
{
    public const KEY = '/^[a-z0-9_]+$/';

    public static function rules(): array
    {
        $key = ['required', 'string', 'max:60', 'regex:'.self::KEY];

        return [
            'population' => ['sometimes', 'nullable', 'array'],
            'population.dimensions' => ['sometimes', 'array', 'max:20'],
            'population.dimensions.*.key' => array_merge($key, ['distinct', 'not_in:'.implode(',', array_column(JobdomainCapabilities::UNIVERSAL_DIMENSIONS, 'key'))]),
            'population.dimensions.*.label' => ['required', 'string', 'max:100'],
            'population.dimensions.*.order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'population.dimensions.*.confirm' => ['nullable', 'boolean'],
            'population.dimensions.*.depends_on' => ['nullable', 'array', 'max:3'],
            'population.dimensions.*.values' => ['required', 'array', 'min:1', 'max:50'],
            'population.dimensions.*.values.*.key' => $key,
            'population.dimensions.*.values.*.label' => ['required', 'string', 'max:100'],
            'population.dimensions.*.title_hints' => ['nullable', 'array', 'max:50'],
            'population.dimensions.*.title_hints.*' => ['string', 'max:300'],
            'population.activity_evidence' => ['nullable', 'array', 'max:20'],
            'act_presets' => ['sometimes', 'nullable', 'array', 'max:50'],
            'act_presets.*.key' => array_merge($key, ['distinct']),
            'act_presets.*.name' => ['required', 'string', 'max:100'],
            'act_presets.*.unit' => ['nullable', 'string', 'max:40'],
            'activities' => ['sometimes', 'nullable', 'array', 'max:50'],
            'activities.*.key' => array_merge($key, ['distinct']),
            'activities.*.label' => ['required', 'string', 'max:100'],
        ];
    }

    public function payload(Jobdomain $jd): array
    {
        $caps = JobdomainCapabilities::for($jd->key);
        // the activities a position may declare : the universal ones (contributed by modules, `module: true`) and the trade's
        $caps['activities'] = array_merge(
            array_map(fn ($k) => ['key' => $k, 'label' => $k, 'module' => true], \App\Core\Fields\TagDictionary::ACTIVITIES),
            array_map(fn ($a) => $a + ['module' => false], array_values(array_filter($caps['activities'], fn ($a) => ! in_array($a['key'], \App\Core\Fields\TagDictionary::ACTIVITIES, true)))));

        return [
            'capabilities' => $caps,
            'code' => JobdomainCapabilities::code($jd->key),
            // MF-4 — the overlay's blocks (null when the trade runs on Leezr's values) and its version (every change and
            // reset increments it ; the audit log keeps each version's before / after)
            'overlay' => array_intersect_key((array) ($jd->capabilities ?? []), array_flip(JobdomainCapabilities::BLOCKS)) ?: null,
            'version' => (int) (($jd->capabilities ?? [])['version'] ?? 0),
            'universal' => ['dimensions' => JobdomainCapabilities::UNIVERSAL_DIMENSIONS, 'activities' => \App\Core\Fields\TagDictionary::ACTIVITIES],
        ];
    }

    public function reset(Jobdomain $jd, ?int $actorId): array
    {
        $before = (array) ($jd->capabilities ?? []);
        $version = (int) ($before['version'] ?? 0) + 1;
        $jd->forceFill(['capabilities' => ['version' => $version]])->save();
        app(AuditLogger::class)->logPlatform('jobdomain.capabilities_reset', 'jobdomain', $jd->key, ['actorId' => $actorId,
            'metadata' => ['version' => $version, 'before' => array_diff_key($before, ['version' => 1])]]);

        return $this->payload($jd->fresh());
    }

    /** @param array<string, mixed> $input validated blocks (absent = unchanged, null = back to the code defaults) */
    public function apply(Jobdomain $jd, array $input, ?int $actorId): array
    {
        $this->assertCoherent($input);
        $overlay = (array) ($jd->capabilities ?? []);
        foreach (JobdomainCapabilities::BLOCKS as $b) {
            if (! array_key_exists($b, $input)) {
                continue;
            }
            if ($input[$b] === null) {
                unset($overlay[$b]);
            } elseif ($b === 'activities') {
                // the universal activities (contributed by modules) are never the trade's own : not stored in its overlay
                $own = array_values(array_filter((array) $input[$b], fn ($a) => ! in_array($a['key'] ?? null, \App\Core\Fields\TagDictionary::ACTIVITIES, true)));
                $overlay[$b] = JobdomainCapabilities::normalize([$b => $own])[$b];
            } else {
                $overlay[$b] = $b === 'population' ? JobdomainCapabilities::normalize(['population' => $input[$b]])['population'] : JobdomainCapabilities::normalize([$b => $input[$b]])[$b];
            }
        }
        $before = array_diff_key((array) ($jd->capabilities ?? []), ['version' => 1]);
        $version = (int) (($jd->capabilities ?? [])['version'] ?? 0) + 1;
        $after = array_diff_key($overlay, ['version' => 1]);
        $jd->forceFill(['capabilities' => $after + ['version' => $version]])->save();
        app(AuditLogger::class)->logPlatform('jobdomain.capabilities_updated', 'jobdomain', $jd->key, ['actorId' => $actorId,
            'metadata' => ['blocks' => array_values(array_intersect(JobdomainCapabilities::BLOCKS, array_keys($input))), 'version' => $version, 'before' => $before, 'after' => $after]]);

        return $this->payload($jd->fresh());
    }

    /** title hints compile ; a dependency names another dimension of the trade and one of its values ; evidence targets declared values */
    private function assertCoherent(array $input): void
    {
        $dims = collect((array) (($input['population'] ?? [])['dimensions'] ?? []))->keyBy('key');
        $values = $dims->map(fn ($d) => array_column((array) $d['values'], 'key'));
        $errors = [];
        foreach ($dims as $k => $d) {
            foreach ((array) ($d['title_hints'] ?? []) as $value => $pattern) {
                if (! in_array($value, $values[$k], true) || @preg_match((string) $pattern, '') === false) {
                    $errors["population.dimensions.$k.title_hints"] = __('validation.regex', ['attribute' => 'title_hints']);
                }
            }
            foreach ((array) ($d['depends_on'] ?? []) as $dim => $v) {
                if ($dim === $k || ! in_array($v, (array) ($values[$dim] ?? []), true)) {
                    $errors["population.dimensions.$k.depends_on"] = __('validation.in', ['attribute' => 'depends_on']);
                }
            }
        }
        foreach ((array) (($input['population'] ?? [])['activity_evidence'] ?? []) as $tag => $map) {
            foreach ((array) $map as $dim => $v) {
                if (! preg_match(self::KEY, (string) $tag) || ! in_array($v, (array) ($values[$dim] ?? []), true)) {
                    $errors['population.activity_evidence'] = __('validation.in', ['attribute' => 'activity_evidence']);
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
