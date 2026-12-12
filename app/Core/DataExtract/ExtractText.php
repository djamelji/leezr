<?php

namespace App\Core\DataExtract;

use Illuminate\Support\Facades\Lang;

/**
 * P1c-3 bis (ADR-966.27) — the readable texts of an archive (manifest descriptions, LISEZMOI, exclusions) in the archive
 * language : the English source lives with the code that writes it, a translation in lang/{locale}/dataExtract.php.
 * Explicit fallback : a text not translated in the archive language is written in English, never as a raw key.
 * Only texts are translated — keys, codes, identifiers, types and values never are.
 */
final class ExtractText
{
    public const SOURCE = 'en';

    /** @var array<string, true> keys written in English for lack of a translation in a non-source language (checked by the tests) */
    public static array $untranslated = [];

    /** @param  array<string, scalar>  $params  « :name » placeholders */
    public static function t(string $key, string $english, array $params = []): string
    {
        $full = "dataExtract.$key";
        if (app()->getLocale() !== self::SOURCE) {
            if (Lang::has($full, null, false)) {
                return (string) __($full, $params);
            }
            self::$untranslated[$full] = true;
        }

        return self::replace($english, $params);
    }

    /** the language the archive is written in : the current one when it is shipped, else the source */
    public static function language(): string
    {
        $locale = app()->getLocale();

        return $locale === self::SOURCE || Lang::has('dataExtract.language', $locale, false) ? $locale : self::SOURCE;
    }

    private static function replace(string $text, array $params): string
    {
        uksort($params, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a)); // « :count » before « :c »

        return strtr($text, array_combine(array_map(fn ($k) => ":$k", array_keys($params)), array_map('strval', array_values($params))) ?: []);
    }
}
