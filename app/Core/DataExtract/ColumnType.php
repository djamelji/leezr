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
    /**
     * type => [pattern (null : checked otherwise), description for the reader]. Each type names ONE physical representation
     * (a decimal with a point and one with a comma are two types ; a date-time carries its time zone) and, for numbers, its unit.
     */
    public const TYPES = [
        // text and references
        'text' => [null, 'free text written by a person (name, label, note, address)'],
        'html' => [null, 'HTML markup of a document template'],
        'code' => ['/^[A-Za-z0-9][A-Za-z0-9_.:\/-]*$/', 'stable machine code from an open list (no space) — compare it, never translate it'],
        'enum' => [null, 'one of the listed values'],
        'identifier' => ['/^\S(.*\S)?$/su', 'stable reference (opaque text) — use it to join files, never to compute'],
        'identifier_list' => ['/^[^,\s]([^,]*[^,\s])?(, ?[^,\s]([^,]*[^,\s])?)*$/u', 'several references separated by a comma'],
        'email' => ['/^[^@\s]+@[^@\s]+$/', 'e-mail address'],
        'url' => ['/^https?:\/\/\S+$/', 'web address'],
        'mime' => ['/^[a-z]+\/[A-Za-z0-9.+-]+$/', 'media type of a file (« application/pdf »)'],
        'color' => ['/^#[0-9A-Fa-f]{3,8}$/', 'colour, hexadecimal « #RRGGBB »'],
        'country' => ['/^[A-Z]{2}$/', 'country, ISO 3166-1 alpha-2'],
        'currency' => ['/^[A-Z]{3}$/', 'ISO 4217 currency code'],
        'timezone' => ['/^[A-Za-z_]+(\/[A-Za-z0-9_+-]+)*$/', 'IANA time zone (« Europe/Paris »)'],
        'sha256' => ['/^[0-9a-f]{64}$/', 'SHA-256 fingerprint, lowercase hexadecimal'],
        'uuid' => ['/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', 'universally unique identifier'],
        'json' => [null, 'JSON value (object, list or scalar), UTF-8'],
        'boolean' => ['/^(yes|no)$/', 'yes / no'],
        // numbers : never a binary float, the unit is part of the type
        'integer' => ['/^-?\d+$/', 'whole number'],
        'integer_range' => ['/^\d+(-\d+)?$/', 'whole number or range « 3-4 »'],
        'decimal' => ['/^-?\d+(\.\d+)?$/', 'exact decimal number, POINT as decimal separator (« 35.00 »)'],
        'decimal_comma' => ['/^-?\d+(,\d+)?$/', 'exact decimal number, COMMA as decimal separator, no thousands separator (« 9,90 »)'],
        'amount_cents' => ['/^-?\d+$/', 'amount in minor units (cents) of the currency of the row : 990 = 9.90'],
        'basis_points' => ['/^-?\d+$/', 'rate in basis points : 2500 = 25 %'],
        'hundredths' => ['/^-?\d+$/', 'quantity in hundredths : 150 = 1.5 (days)'],
        'minutes' => ['/^-?\d+$/', 'duration in minutes'],
        'bytes' => ['/^\d+$/', 'size in bytes'],
        // time
        'date' => ['/^\d{4}-\d{2}-\d{2}$/', 'calendar date YYYY-MM-DD'],
        'period' => ['/^\d{4}(-\d{2}){0,2}$/', 'period : year YYYY, month YYYY-MM or day YYYY-MM-DD'],
        'month_year' => ['/^\d{2}\/\d{4}$/', 'month MM/YYYY'],
        'datetime_iso' => ['/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', 'instant ISO 8601 with its UTC offset (JSON files)'],
        'datetime_utc' => ['/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', 'instant YYYY-MM-DD HH:MM:SS in UTC (as recorded)'],
        'datetime_local' => ['/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', 'date and time YYYY-MM-DD HH:MM[:SS] in the company time zone (conventions.time_zone)'],
        'datetime_zoned' => ['/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', 'date and time YYYY-MM-DD HH:MM[:SS] in the time zone given by the row\'s « timezone » column'],
        'time' => ['/^\d{2}:\d{2}(:\d{2})?$/', 'time of day HH:MM[:SS] (wall clock, no time zone)'],
        'duration_hhmm' => ['/^\d{2,}:\d{2}$/', 'duration HH:MM (hours may exceed 24)'],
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

        return array_filter(['type' => $t['type'], 'nullable' => $t['nullable'], 'values' => $t['values'], 'format' => self::text($t['type'])], fn ($v) => $v !== null);
    }

    /** the reader's description of a type, in the archive language (P1c-3 bis) ; the type name itself is never translated */
    public static function text(string $type): string
    {
        return ExtractText::t("types.$type", self::TYPES[$type][1]);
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
        if ($t['type'] === 'json') {
            return json_validate($cell);
        }
        $pattern = self::TYPES[$t['type']][0];

        return $pattern === null || preg_match($pattern, $cell) === 1;
    }
}
