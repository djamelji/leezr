<?php

namespace App\Modules\Workforce\Acts;

/**
 * Lot 1 — act types a JobDomain may SUGGEST (names and units only, never a price : the Company sets its rates). The
 * engine stays universal ; a JobDomain without suggestions simply offers none.
 */
final class ActPresets
{
    public const BY_JOBDOMAIN = [
        'logistique' => [['key' => 'delivery', 'name' => 'Livraison', 'unit' => 'livraison'], ['key' => 'pickup', 'name' => 'Enlèvement', 'unit' => 'enlèvement']],
        'restauration' => [['key' => 'catering_event', 'name' => 'Prestation traiteur', 'unit' => 'prestation'], ['key' => 'home_delivery', 'name' => 'Livraison à domicile', 'unit' => 'livraison']],
        'coiffure' => [['key' => 'haircut', 'name' => 'Coupe', 'unit' => 'coupe'], ['key' => 'colouring', 'name' => 'Coloration', 'unit' => 'coloration'], ['key' => 'blow_dry', 'name' => 'Brushing', 'unit' => 'brushing']],
    ];

    public static function for(?string $jobdomain): array
    {
        return self::BY_JOBDOMAIN[$jobdomain ?? ''] ?? [];
    }
}
