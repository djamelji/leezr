<?php

namespace App\Modules\Integrations\Universal;

/**
 * ADR-871 — the CLOSED list of transformations of the universal connector (no free expression, no executable
 * template): trim, upper, lower, default, if_empty, map (value table), date (format), hours (minutes → decimal hours).
 */
final class Transforms
{
    public const ALLOWED = ['trim', 'upper', 'lower', 'default', 'if_empty', 'map', 'date', 'hours', 'amount']; // ADR-898 : amount

    public static function validate(array $specs): array
    {
        $errors = [];
        foreach ($specs as $i => $t) {
            if (! in_array($t['op'] ?? null, self::ALLOWED, true)) {
                $errors[] = "transform #{$i}: unknown operation";
            }
        }

        return $errors;
    }

    public static function apply(mixed $value, array $specs, string $decimal = '.'): string
    {
        foreach ($specs as $t) {
            $value = match ($t['op'] ?? null) {
                'trim' => trim((string) $value),
                'upper' => mb_strtoupper((string) $value),
                'lower' => mb_strtolower((string) $value),
                'default', 'if_empty' => ($value === null || $value === '') ? (string) ($t['value'] ?? '') : $value,
                'map' => array_key_exists((string) $value, (array) ($t['table'] ?? [])) ? (string) $t['table'][(string) $value] : $value,
                'date' => $value ? \Carbon\Carbon::parse((string) $value)->format((string) ($t['format'] ?? 'Y-m-d')) : '',
                'hours' => number_format(((int) $value) / 60, 2, $decimal, ''),
                // ADR-898 — an amount in cents, written with the template's decimal separator (like the hours)
                'amount' => number_format(((int) $value) / 100, 2, $decimal, ''),
                default => $value,
            };
        }

        return (string) $value;
    }
}
