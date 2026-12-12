<?php

namespace App\Core\DataExtract;

/**
 * P1c-3 (ADR-966.27) — the closed vocabulary of column types of the extraction contract v2. A module DECLARES the type of
 * each column it exports (DatasetDefinition::$columnTypes) ; nothing is inferred from a column's name or from the database
 * schema (a producer formats its values : « issued_at » is a date, an amount is written « 9,90 »). Every declared type is
 * a format the archive really contains : the verifier checks it cell by cell (tests), so a declaration never lies.
 *
 * Declaration syntax : « type », « type? » (nullable : an empty cell), « enum:a|b|c » (« enum:a|b? » nullable).
 */
final class ColumnType
{
    /** type => [pattern (null : any text), description for the reader] */
    public const TYPES = [
        'text' => [null, 'free text'],
        'identifier' => ['/^.+$/su', 'stable reference (opaque text) — use it to join files, never to compute'],
        'integer' => ['/^-?\d+$/', 'whole number'],
        'decimal_comma' => ['/^-?\d+(,\d+)?$/', 'decimal number, comma as decimal separator, no thousands separator (« 9,90 » : nine point nine)'],
        'date' => ['/^\d{4}-\d{2}-\d{2}$/', 'calendar date YYYY-MM-DD'],
        'datetime_minute' => ['/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', 'date and time YYYY-MM-DD HH:MM, in the archive time zone'],
        'datetime_second' => ['/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', 'date and time YYYY-MM-DD HH:MM:SS, in the archive time zone'],
        'duration_hhmm' => ['/^\d{2,}:\d{2}$/', 'duration HH:MM (hours may exceed 24)'],
        'currency' => ['/^[A-Z]{3}$/', 'ISO 4217 currency code'],
        'email' => ['/^[^@\s]+@[^@\s]+$/', 'e-mail address'],
        'enum' => [null, 'one of the listed values'],
    ];

    /** @return array{type: string, nullable: bool, values: ?list<string>} */
    public static function parse(string $spec): array
    {
        $nullable = str_ends_with($spec, '?');
        $spec = rtrim($spec, '?');
        [$type, $values] = str_contains($spec, ':') ? explode(':', $spec, 2) : [$spec, null];
        if (! isset(self::TYPES[$type]) || ($type === 'enum') !== ($values !== null) || $values === '') {
            throw new \InvalidArgumentException("unknown column type « $spec »");
        }

        return ['type' => $type, 'nullable' => $nullable, 'values' => $values === null ? null : explode('|', $values)];
    }

    /** the manifest's description of a declared column */
    public static function describe(string $spec): array
    {
        $t = self::parse($spec);

        return array_filter(['type' => $t['type'], 'nullable' => $t['nullable'], 'values' => $t['values'], 'format' => self::TYPES[$t['type']][1]], fn ($v) => $v !== null);
    }

    /** does a CSV cell (as written, before the formula guard is undone) satisfy the declared type ? */
    public static function accepts(string $spec, string $cell): bool
    {
        $t = self::parse($spec);
        if ($cell === '') {
            return $t['nullable'];
        }
        if ($t['type'] === 'enum') {
            return in_array($cell, $t['values'], true);
        }
        $pattern = self::TYPES[$t['type']][0];

        return $pattern === null || preg_match($pattern, $cell) === 1;
    }
}
