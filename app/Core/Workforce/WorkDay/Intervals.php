<?php

namespace App\Core\Workforce\WorkDay;

use Carbon\CarbonImmutable;

/**
 * C3 (ADR-907) — half-open time intervals [from, to) on UTC instants. Pure arithmetic : normalise (sort + merge),
 * intersect, subtract, total minutes. Used by the canonical day to PARTITION the planned time (doc 04 §2).
 */
final class Intervals
{
    /** @param array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> $xs */
    public static function normalise(array $xs): array
    {
        $xs = array_values(array_filter($xs, fn ($x) => $x[0] < $x[1]));
        usort($xs, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($xs as $x) {
            $n = count($out);
            if ($n && $x[0] <= $out[$n - 1][1]) {
                $out[$n - 1][1] = max($out[$n - 1][1], $x[1]);
            } else {
                $out[] = [$x[0], $x[1]];
            }
        }

        return $out;
    }

    public static function intersect(array $a, array $b): array
    {
        $out = [];
        foreach (self::normalise($a) as $x) {
            foreach (self::normalise($b) as $y) {
                $s = max($x[0], $y[0]);
                $e = min($x[1], $y[1]);
                if ($s < $e) {
                    $out[] = [$s, $e];
                }
            }
        }

        return self::normalise($out);
    }

    public static function subtract(array $a, array $b): array
    {
        $rest = self::normalise($a);
        foreach (self::normalise($b) as $y) {
            $next = [];
            foreach ($rest as $x) {
                if ($y[1] <= $x[0] || $y[0] >= $x[1]) {
                    $next[] = $x;

                    continue;
                }
                if ($y[0] > $x[0]) {
                    $next[] = [$x[0], $y[0]];
                }
                if ($y[1] < $x[1]) {
                    $next[] = [$y[1], $x[1]];
                }
            }
            $rest = $next;
        }

        return $rest;
    }

    /** Real minutes (instants : a DST night is counted as it is lived). */
    public static function minutes(array $xs): int
    {
        return (int) array_sum(array_map(fn ($x) => intdiv($x[1]->getTimestamp() - $x[0]->getTimestamp(), 60), self::normalise($xs)));
    }
}
