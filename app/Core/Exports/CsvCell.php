<?php

namespace App\Core\Exports;

/**
 * ADR-964.5 — CSV formula injection guard (OWASP « CSV injection »). A text cell starting with = + - @ TAB or CR is run
 * as a formula by Excel / LibreOffice when the operator opens the export : such a cell is prefixed with a quote so it is
 * shown as text. Numbers (« -10.5 ») and phones (« +33 6 12 34 56 78 ») are left as they are.
 */
final class CsvCell
{
    public static function safe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }
        // a phone (« +33 6 12 34 56 78 ») or a signed figure is data, not a formula : kept as it is
        if (preg_match('/^[+-][\d\s().,\/-]*$/', $value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /** @param  array<int, mixed>  $row */
    public static function row(array $row): array
    {
        return array_map([self::class, 'safe'], $row);
    }
}
