<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * P1-8 — public holidays per Market (data). France : the eleven national public holidays of the Labour Code
 * (art. L3133-1), explicit dates — Easter Monday, Ascension and Whit Monday are written out, not computed at run time.
 * Regional days (Alsace-Moselle : Good Friday, 26 December) are NOT included (they depend on the work place, a company
 * choice not modelled yet). Idempotent : insert-or-ignore, existing rows are never modified.
 */
class MarketPublicHolidaySeeder extends Seeder
{
    public const SOURCE_FR = 'Code du travail, art. L3133-1';

    /** @var array<string, array<int, array<string, string>>> */
    public const FR = [
        2025 => ['2025-01-01' => "Jour de l'an", '2025-04-21' => 'Lundi de Pâques', '2025-05-01' => 'Fête du Travail', '2025-05-08' => 'Victoire 1945',
            '2025-05-29' => 'Ascension', '2025-06-09' => 'Lundi de Pentecôte', '2025-07-14' => 'Fête nationale', '2025-08-15' => 'Assomption',
            '2025-11-01' => 'Toussaint', '2025-11-11' => 'Armistice 1918', '2025-12-25' => 'Noël'],
        2026 => ['2026-01-01' => "Jour de l'an", '2026-04-06' => 'Lundi de Pâques', '2026-05-01' => 'Fête du Travail', '2026-05-08' => 'Victoire 1945',
            '2026-05-14' => 'Ascension', '2026-05-25' => 'Lundi de Pentecôte', '2026-07-14' => 'Fête nationale', '2026-08-15' => 'Assomption',
            '2026-11-01' => 'Toussaint', '2026-11-11' => 'Armistice 1918', '2026-12-25' => 'Noël'],
        2027 => ['2027-01-01' => "Jour de l'an", '2027-03-29' => 'Lundi de Pâques', '2027-05-01' => 'Fête du Travail', '2027-05-06' => 'Ascension',
            '2027-05-08' => 'Victoire 1945', '2027-05-17' => 'Lundi de Pentecôte', '2027-07-14' => 'Fête nationale', '2027-08-15' => 'Assomption',
            '2027-11-01' => 'Toussaint', '2027-11-11' => 'Armistice 1918', '2027-12-25' => 'Noël'],
    ];

    public function run(): void
    {
        $now = now();
        foreach (self::FR as $days) {
            foreach ($days as $date => $name) {
                DB::table('market_public_holidays')->insertOrIgnore(['market_key' => 'FR', 'date' => $date, 'name' => $name, 'scope' => 'national',
                    'source' => self::SOURCE_FR, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
