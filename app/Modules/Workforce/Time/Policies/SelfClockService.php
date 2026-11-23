<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\UseCases\ClockInUseCase;
use App\Modules\Workforce\UseCases\ClockOutUseCase;
use Illuminate\Support\Facades\DB;

/** ADR-870 — clock in / out through the single engine, wrapped by the effective policy (one transaction). */
final class SelfClockService
{
    /** channel → TimeEntry.source (the engine's existing vocabulary, extended with qr) */
    private const SOURCE = ['web' => 'manual', 'mobile' => 'mobile', 'qr' => 'qr', 'kiosk' => 'kiosk'];

    public function clockIn(Employee $me, string $channel, ?array $position, ?WorkLocation $site): TimeEntry
    {
        $policy = TimeClockGate::assertCanClock($me, $channel, $position, $site);

        return DB::transaction(function () use ($me, $channel, $policy, $position, $site) {
            $entry = app(ClockInUseCase::class)->execute($me, self::SOURCE[$channel]);
            $pos = TimeClockGate::record($entry, 'clock_in', $policy, $position, $site);

            return $entry->setAttribute('position_status', $pos?->zone_status);
        });
    }

    /** An open punch is always closable (never trap someone at work), but the position rules still apply. */
    public function clockOut(Employee $me, TimeEntry $entry, string $channel, ?array $position, ?WorkLocation $site): TimeEntry
    {
        $policy = TimePolicyResolver::at($me);
        if ($policy['geolocation'] === 'required' && ! $site && in_array($channel, ['web', 'mobile'], true) && ! TimeClockGate::validPosition($position)) {
            throw new \DomainException(__('time_policy.position_required', ['why' => (string) $policy['geo_justification']]));
        }

        return DB::transaction(function () use ($entry, $policy, $position, $site) {
            $out = app(ClockOutUseCase::class)->execute($entry);
            $pos = TimeClockGate::record($out, 'clock_out', $policy, $position, $site);

            return $out->setAttribute('position_status', $pos?->zone_status);
        });
    }

    /** (Re)generate a site's QR secret: the previous poster stops working. */
    public function regenerateSiteQr(WorkLocation $site): string
    {
        $site->forceFill(['qr_secret' => \Illuminate\Support\Str::random(40)])->save();

        return SiteQr::token($site);
    }
}
