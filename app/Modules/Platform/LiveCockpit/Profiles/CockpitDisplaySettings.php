<?php

namespace App\Modules\Platform\LiveCockpit\Profiles;

/**
 * ADR-967.12 (Mission 2, LC-4) — the settings of a Command Center screen, as GROUPS (the DM-4 configuration contract) :
 *   display    : indicator order and hidden indicators (always within the device's grant)
 *   views      : view order and hidden views (overview, commercial, finance, activity, systems)
 *   rotation   : automatic rotation on/off, seconds per view
 *   animations : event animations (counters, celebration) on/off
 *   sounds     : celebration sounds — OFF by default — and their volume
 *   night      : a night range with an explicit time zone ; dimmed screen, animations / sounds kept or not
 *   wake_lock  : keep the screen awake (independent from the night : never released at night without an explicit choice)
 *   orientation: auto | portrait | landscape — the screen locks its orientation where the browser allows it (full
 *                screen) ; `rotate` (OFF by default, explicit choice) turns the Command Center a quarter where it cannot
 *                lock (a wall TV mounted vertically) — never imposed (iPhone safe areas, touch)
 *   celebrations : which events are STAGED (new company, confirmed payment, new paying subscription) and for how long
 *                (seconds) — presentation only : receiving an event is a capability of the screen, never of a profile ;
 *                the animation itself and its sound reuse « animations » and « sounds » (no duplicate setting)
 *   currencies : the currencies a money figure / graph is shown in (ISO 4217) — empty = all ; each currency is shown on
 *                its own, never summed nor converted (owner arbitration, multi-currency option A)
 * Presentation only : nothing here grants a metric. Values are bounded ; anything unknown is dropped.
 */
final class CockpitDisplaySettings
{
    public const VIEWS = ['overview', 'trends', 'commercial', 'finance', 'activity', 'systems']; // trends : Mission 2 immersive redesign

    public const GROUPS = ['display', 'views', 'rotation', 'animations', 'sounds', 'night', 'wake_lock', 'orientation', 'celebrations', 'currencies'];

    /** the celebrated events a profile may stage (each needs the screen's own receiving capability) */
    public const CELEBRATION_TYPES = ['company_created', 'payment_succeeded', 'subscription_activated'];

    public const ORIENTATIONS = ['auto', 'portrait', 'landscape']; // Mission 2 : orientation of the screen

    public static function defaults(): array
    {
        return [
            'display' => ['order' => [], 'hidden' => []],
            'views' => ['order' => self::VIEWS, 'hidden' => []],
            'rotation' => ['enabled' => true, 'seconds' => 20],
            'animations' => ['enabled' => true],
            'sounds' => ['enabled' => false, 'volume' => 60],
            'night' => ['enabled' => false, 'start' => '22:00', 'end' => '07:00', 'timezone' => self::defaultTimezone(), 'dim' => 60, 'animations' => false, 'sounds' => false],
            'wake_lock' => ['enabled' => true],
            'orientation' => ['mode' => 'auto', 'rotate' => false],
            'celebrations' => ['types' => self::CELEBRATION_TYPES, 'seconds' => 6],
            'currencies' => ['selected' => []],
        ];
    }

    public static function defaultTimezone(): string
    {
        $tz = (string) config('app.timezone', 'Europe/Paris');

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) && $tz !== 'UTC' ? $tz : 'Europe/Paris';
    }

    /**
     * Every group present, bounded ; metric keys restricted to $metricKeys (the grant of a device, or the registry for a
     * shared profile). @param list<string> $metricKeys
     */
    public static function normalize(array $config, array $metricKeys): array
    {
        $d = self::defaults();
        $g = fn (string $group) => array_replace($d[$group], array_filter((array) ($config[$group] ?? []), fn ($v) => $v !== null));
        $keys = fn ($list, array $allowed) => array_values(array_unique(array_intersect(array_filter((array) $list, 'is_string'), $allowed)));
        $bool = fn ($v, bool $default) => is_bool($v) ? $v : (in_array($v, [0, 1, '0', '1'], true) ? (bool) $v : $default);
        $int = fn ($v, int $min, int $max, int $default) => is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
        $time = fn ($v, string $default) => is_string($v) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $default;

        $display = $g('display');
        $views = $g('views');
        $viewOrder = $keys($views['order'], self::VIEWS);
        $rotation = $g('rotation');
        $sounds = $g('sounds');
        $night = $g('night');
        $tz = is_string($night['timezone']) && in_array($night['timezone'], \DateTimeZone::listIdentifiers(), true) ? $night['timezone'] : $d['night']['timezone'];

        return [
            'display' => ['order' => $keys($display['order'], $metricKeys), 'hidden' => $keys($display['hidden'], $metricKeys)],
            // every view keeps a place : the operator's order first, then the others in the default order
            'views' => ['order' => [...$viewOrder, ...array_values(array_diff(self::VIEWS, $viewOrder))], 'hidden' => $keys($views['hidden'], self::VIEWS)],
            'rotation' => ['enabled' => $bool($rotation['enabled'], true), 'seconds' => $int($rotation['seconds'], 5, 600, 20)],
            'animations' => ['enabled' => $bool($g('animations')['enabled'], true)],
            'sounds' => ['enabled' => $bool($sounds['enabled'], false), 'volume' => $int($sounds['volume'], 0, 100, 60)],
            'night' => ['enabled' => $bool($night['enabled'], false), 'start' => $time($night['start'], '22:00'), 'end' => $time($night['end'], '07:00'),
                'timezone' => $tz, 'dim' => $int($night['dim'], 0, 90, 60), 'animations' => $bool($night['animations'], false), 'sounds' => $bool($night['sounds'], false)],
            'wake_lock' => ['enabled' => $bool($g('wake_lock')['enabled'], true)],
            'orientation' => ['mode' => in_array($g('orientation')['mode'], self::ORIENTATIONS, true) ? $g('orientation')['mode'] : 'auto',
                'rotate' => $bool($g('orientation')['rotate'], false)],
            'celebrations' => ['types' => array_values(array_intersect(self::CELEBRATION_TYPES, array_filter((array) $g('celebrations')['types'], 'is_string'))),
                'seconds' => $int($g('celebrations')['seconds'], 3, 20, 6)],
            'currencies' => ['selected' => array_slice(array_values(array_unique(array_filter(array_map(
                fn ($c) => is_string($c) ? strtoupper(trim($c)) : '', (array) $g('currencies')['selected']), fn ($c) => preg_match('/^[A-Z]{3}$/', $c) === 1))), 0, 20)],
        ];
    }

    /** Validation rules of each group (relative keys). */
    public static function groupRules(): array
    {
        return [
            'display' => ['order' => ['sometimes', 'array', 'max:100'], 'order.*' => ['string', 'max:80'], 'hidden' => ['sometimes', 'array', 'max:100'], 'hidden.*' => ['string', 'max:80']],
            'views' => ['order' => ['sometimes', 'array', 'max:10'], 'order.*' => ['string', 'in:'.implode(',', self::VIEWS)], 'hidden' => ['sometimes', 'array', 'max:10'], 'hidden.*' => ['string', 'in:'.implode(',', self::VIEWS)]],
            'rotation' => ['enabled' => ['sometimes', 'boolean'], 'seconds' => ['sometimes', 'integer', 'min:5', 'max:600']],
            'animations' => ['enabled' => ['sometimes', 'boolean']],
            'sounds' => ['enabled' => ['sometimes', 'boolean'], 'volume' => ['sometimes', 'integer', 'min:0', 'max:100']],
            'night' => ['enabled' => ['sometimes', 'boolean'], 'start' => ['sometimes', 'date_format:H:i'], 'end' => ['sometimes', 'date_format:H:i'],
                'timezone' => ['sometimes', 'timezone:all'], 'dim' => ['sometimes', 'integer', 'min:0', 'max:90'], 'animations' => ['sometimes', 'boolean'], 'sounds' => ['sometimes', 'boolean']],
            'wake_lock' => ['enabled' => ['sometimes', 'boolean']],
            'celebrations' => ['types' => ['sometimes', 'array', 'max:3'], 'types.*' => ['string', 'in:'.implode(',', self::CELEBRATION_TYPES)], 'seconds' => ['sometimes', 'integer', 'min:3', 'max:20']],
            'orientation' => ['mode' => ['sometimes', 'string', 'in:'.implode(',', self::ORIENTATIONS)], 'rotate' => ['sometimes', 'boolean']],
            'currencies' => ['selected' => ['sometimes', 'array', 'max:20'], 'selected.*' => ['string', 'regex:/^[A-Za-z]{3}$/']],
        ];
    }

    /** Laravel rules for a full settings map under $prefix (e.g. "settings" or "overrides"). */
    public static function rules(string $prefix, bool $nullableGroups = false): array
    {
        $out = [$prefix => $nullableGroups ? ['sometimes', 'array'] : ['present', 'array']];
        foreach (self::groupRules() as $group => $rules) {
            $out["$prefix.$group"] = $nullableGroups ? ['nullable', 'array'] : ['sometimes', 'array'];
            foreach ($rules as $k => $r) {
                $out["$prefix.$group.$k"] = $r;
            }
        }

        return $out;
    }
}
