<?php

namespace App\Core\Live;

use Illuminate\Support\Facades\DB;

/** ADR-880 — aggregated counters of the event bus (no payload, no company label). */
final class OutboxStats
{
    /** @return array<string, int> consumer key => consumptions since the date */
    public static function consumptionsSince(\DateTimeInterface $since): array
    {
        return DB::table('event_consumptions')->where('processed_at', '>=', $since)->selectRaw('consumer, count(*) as n')->groupBy('consumer')->pluck('n', 'consumer')->map(fn ($n) => (int) $n)->all();
    }
}
