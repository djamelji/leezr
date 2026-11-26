<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryPosition;
use App\Core\Workforce\WorkLocation;

/**
 * ADR-870 — what every clock channel goes through BEFORE and AFTER the single engine (ClockIn/ClockOut use cases):
 *  - mode C: no individual clocking (refused, whatever the channel); mode B: the day is declared, not clocked;
 *  - the channel must be allowed by the effective policy (and its provider really configured);
 *  - geolocation is proportionate: « off » never stores a position (even if the device sent one); « conditional »
 *    accepts a refusal (marked « no position » for review); « required » refuses a web/mobile punch without a
 *    position and points to the alternatives (site QR, kiosk, correction request). A site QR is a proof of place.
 *  - out of zone or low accuracy never blocks by default: it is flagged for the manager.
 * Positions are rounded (4 decimals ≈ 11 m), punctual, and purged after the Market retention.
 */
final class TimeClockGate
{
    public const LOW_ACCURACY_M = 500;

    /** @return array the effective policy (to be passed to record()) */
    public static function assertCanClock(Employee $employee, string $channel, ?array $position, ?WorkLocation $qrSite = null): array
    {
        $p = TimePolicyResolver::at($employee);
        if ($p['mode'] === 'C') {
            throw new \DomainException(__('time_policy.mode_c_no_clock'));
        }
        if ($p['mode'] === 'D') { // Lot 1 — acts only (independent / contractor) : services are declared, never punched
            throw new \DomainException(__('time_policy.mode_d_no_clock'));
        }
        if ($p['mode'] === 'B') {
            throw new \DomainException(__('time_policy.mode_b_declare'));
        }
        if (! in_array($channel, $p['channels'], true)) {
            throw new \DomainException(__('time_policy.channel_not_allowed', ['channel' => __('time_policy.channels.'.$channel)]));
        }
        if ($p['geolocation'] === 'required' && ! $qrSite && in_array($channel, ['web', 'mobile'], true) && ! self::validPosition($position)) {
            throw new \DomainException(__('time_policy.position_required', ['why' => (string) $p['geo_justification']]));
        }

        return $p;
    }

    /** Store the punctual position verdict for a punch (or nothing at all when geolocation is off). */
    public static function record(TimeEntry $entry, string $event, array $policy, ?array $position, ?WorkLocation $qrSite = null): ?TimeEntryPosition
    {
        if ($policy['geolocation'] === 'off' && ! $qrSite) {
            return null; // never store a position the policy does not need
        }
        $base = ['company_id' => $entry->company_id, 'time_entry_id' => $entry->id, 'event' => $event, 'received_at' => now(),
            'purge_after' => now()->addDays(max(1, (int) $policy['geo_retention_days']))->toDateString()];

        if ($qrSite) {
            return TimeEntryPosition::create($base + ['zone_status' => 'site_verified', 'work_location_id' => $qrSite->id]);
        }
        if (! self::validPosition($position)) {
            return TimeEntryPosition::create($base + ['zone_status' => 'no_position']);
        }

        $lat = round((float) $position['lat'], 4);
        $lng = round((float) $position['lng'], 4);
        $acc = isset($position['accuracy']) ? (int) round((float) $position['accuracy']) : null;
        [$status, $site] = self::zone($entry, $lat, $lng, $acc, (int) $policy['geo_radius_m']);

        return TimeEntryPosition::create($base + [
            'latitude' => $lat, 'longitude' => $lng, 'accuracy_m' => $acc, 'zone_status' => $status, 'work_location_id' => $site?->id,
            'device_at' => isset($position['at']) ? \Carbon\Carbon::parse($position['at']) : null,
        ]);
    }

    public static function validPosition(?array $p): bool
    {
        return is_array($p) && isset($p['lat'], $p['lng']) && is_numeric($p['lat']) && is_numeric($p['lng'])
            && abs((float) $p['lat']) <= 90 && abs((float) $p['lng']) <= 180;
    }

    /** Zone check against the work location of today's shift, else the company's geolocated sites. */
    private static function zone(TimeEntry $entry, float $lat, float $lng, ?int $acc, int $radius): array
    {
        if ($acc !== null && $acc > self::LOW_ACCURACY_M) {
            return ['low_accuracy', null];
        }
        $planned = Shift::withoutGlobalScopes()->where('company_id', $entry->company_id)->where('employee_id', $entry->employee_id)
            ->whereDate('date', $entry->date)->whereNotNull('work_location_id')->pluck('work_location_id')->all();
        $sites = WorkLocation::withoutGlobalScopes()->where('company_id', $entry->company_id)->whereNotNull('latitude')->whereNotNull('longitude')
            ->when($planned, fn ($q) => $q->whereIn('id', $planned))->get();
        if ($sites->isEmpty()) {
            return ['unknown_zone', null];
        }
        foreach ($sites as $s) {
            $limit = (int) ($s->geo_radius_m ?: $radius) + (int) ($acc ?? 0);
            if (self::distance($lat, $lng, (float) $s->latitude, (float) $s->longitude) <= $limit) {
                return ['in_zone', $s];
            }
        }

        return ['out_of_zone', null];
    }

    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
