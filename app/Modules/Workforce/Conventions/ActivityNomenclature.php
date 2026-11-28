<?php

namespace App\Modules\Workforce\Conventions;

/**
 * ADR-932 — the official activity nomenclature of a Market (data, never a country test) : code → label. FR = INSEE,
 * NAF rév. 2 (2008), list of sub-classes (resources/data/naf-rev2-fr.json, converted from the INSEE file as published).
 */
final class ActivityNomenclature
{
    private static array $cache = [];

    public static function reference(string $market): ?string
    {
        return config("conventions.nomenclature.$market.reference");
    }

    /** @return array<string, string> */
    public static function all(string $market): array
    {
        if (! array_key_exists($market, self::$cache)) {
            $path = config("conventions.nomenclature.$market.path");
            self::$cache[$market] = $path && is_file(base_path($path)) ? (array) json_decode((string) file_get_contents(base_path($path)), true) : [];
        }

        return self::$cache[$market];
    }

    public static function label(string $market, string $code): ?string
    {
        return self::all($market)[$code] ?? null;
    }

    /** the nomenclature section of a code (official division ranges of the Market's nomenclature) */
    public static function section(string $market, string $code): ?string
    {
        $division = (int) substr($code, 0, 2);
        foreach ((array) config("conventions.nomenclature.$market.sections", []) as $section => [$from, $to]) {
            if ($division >= $from && $division <= $to) {
                return $section;
            }
        }

        return null;
    }

    public static function exists(string $market, string $code): bool
    {
        return isset(self::all($market)[$code]);
    }
}
