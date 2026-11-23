<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\ReadModels\TimeEntryReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-870 — self-service clock in / out through the SINGLE engine (ClockIn/ClockOut use cases), wrapped by the
 * effective time policy (TimeClockGate): mode, channel, proportionate geolocation, site QR proof.
 * `channel` ∈ web | mobile | qr ; `position` = {lat, lng, accuracy, at} only when the policy asks for it ;
 * `site` = the scanned site QR token.
 */
class SelfClockController
{
    use \App\Modules\Workforce\Http\Concerns\RespondsToDomainRefusals;

    public function __construct(private readonly SelfClockService $clock) {}

    public function clockIn(Request $request): JsonResponse
    {
        [$me, $channel, $position, $site] = $this->input($request);

        return $this->domain(fn () => $this->clock->clockIn($me, $channel, $position, $site), 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        [$me, $channel, $position, $site] = $this->input($request);
        $entry = TimeEntryReadModel::latestActiveOrFail($me->company_id, $me->id);

        return $this->domain(fn () => $this->clock->clockOut($me, $entry, $channel, $position, $site));
    }

    private function input(Request $request): array
    {
        $v = $request->validate([
            'channel' => 'nullable|in:web,mobile,qr',
            'source' => 'nullable|in:manual,mobile,kiosk', // historical clients
            'site' => 'nullable|string|max:120',
            'position' => 'nullable|array', 'position.lat' => 'nullable|numeric', 'position.lng' => 'nullable|numeric',
            'position.accuracy' => 'nullable|numeric|min:0', 'position.at' => 'nullable|date',
        ]);
        $me = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
        $site = SiteQr::resolve((int) $me->company_id, $v['site'] ?? null);
        if (($v['site'] ?? null) && ! $site) {
            abort(response()->json(['message' => __('time_policy.bad_site_qr')], 422));
        }
        $channel = $site ? 'qr' : ($v['channel'] ?? (($v['source'] ?? null) === 'mobile' ? 'mobile' : 'web'));

        return [$me, $channel, $v['position'] ?? null, $site];
    }
}
