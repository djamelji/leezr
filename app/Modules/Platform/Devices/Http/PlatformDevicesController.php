<?php

namespace App\Modules\Platform\Devices\Http;

use App\Core\Auth\RecentStepUp;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use App\Modules\Platform\Devices\PlatformDeviceOperations;
use App\Platform\Models\PlatformUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-967.1 — Platform › Devices API (screens in DM-3). Routes : view_devices to read, manage_devices to act ;
 * fresh second factor and physical code confirmation enforced in PlatformDeviceOperations.
 */
class PlatformDevicesController
{
    public function __construct(private readonly PlatformDeviceOperations $ops) {}

    /** Server pagination ; filters : q (name), status, presence (computed from last_seen_at with the same thresholds). */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'in:active,suspended,revoked'],
            'presence' => ['nullable', 'string', 'in:online,unstable,offline,unknown'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $page = Device::query()->where('status', '!=', 'pending')
            ->when($f['q'] ?? null, fn ($q, $s) => $q->whereRaw("name LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s).'%']))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['presence'] ?? null, fn ($q, $p) => \App\Modules\Platform\Devices\DevicePresenceFilter::apply($q, $p))
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->paginate((int) ($f['per_page'] ?? 25));
        $reliable = \App\Core\Devices\DeviceAvailability::supervisionReliable();
        $profiles = \App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()
            ->whereIn('id', collect($page->items())->pluck('profile_id')->filter()->unique()->all())->get(['id', 'public_id', 'name'])
            ->mapWithKeys(fn ($p) => [$p->id => ['id' => $p->public_id, 'name' => $p->name]])->all();

        return response()->json([
            // Mission 2 (owner) : the list says which display profile each screen uses (administration without detours)
            'devices' => collect($page->items())->map(fn (Device $d) => [...self::present($d, $reliable), 'profile' => $profiles[$d->profile_id] ?? null]),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'summary' => \App\Modules\Platform\Devices\DevicePresenceFilter::summary(), 'supervision_reliable' => $reliable,
        ]);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        $stepUp = $request->hasSession() && $request->user('platform') ? RecentStepUp::validUntil($request->session(), $request->user('platform'), 'platform') : null;

        return response()->json(['device' => self::present($device, \App\Core\Devices\DeviceAvailability::supervisionReliable()),
            'sessions' => $device->sessions()->orderByDesc('started_at')->limit(50)
                ->get(['started_at', 'last_heartbeat_at', 'ended_at', 'closed_at', 'end_reason', 'ip', 'app_version']),
            'responsible' => $device->responsible_user_id ? PlatformUser::query()->find($device->responsible_user_id, ['id', 'first_name', 'last_name'])?->only(['id', 'display_name']) : null,
            'audit' => self::auditOf($device),
            // Mission 2 : until when a recent strong authentication of THIS operator spares the code of an extension
            'step_up_until' => $stepUp?->format(DATE_ATOM)]);
    }

    /** ADR-967.5 — the closed registry, as the pairing dialog offers it (capabilities with the permission they need). */
    public function applications(\App\Core\Devices\DeviceApplicationRegistry $registry): JsonResponse
    {
        return response()->json(['applications' => collect($registry->all())->filter(fn ($a) => in_array('platform', $a->ownerScopes(), true))
            ->map(fn ($a) => ['key' => $a->key(), 'label' => $a->label(),
                'capabilities' => collect($a->capabilities())->map(fn ($c, $k) => ['key' => $k, 'label' => $c['label'], 'permission' => $c['permission'], 'group' => $c['group'] ?? null])->values()])
            ->values()]);
    }

    /** ADR-967.5 — operators a device can be transferred to : active and holding manage_devices (rechecked at transfer). */
    public function operators(): JsonResponse
    {
        $policy = app(\App\Modules\Platform\Devices\PlatformDeviceCoveragePolicy::class);

        return response()->json(['operators' => PlatformUser::query()->orderBy('first_name')->get()
            ->filter(fn (PlatformUser $u) => $policy->operatorIsActive($u->id) && $u->hasPermission('manage_devices'))
            ->map(fn (PlatformUser $u) => ['id' => $u->id, 'display_name' => $u->display_name])->values()]);
    }

    /** The device's own trail : its lifecycle and its pairings (approval, re-pairing, refusal). Never a secret. */
    private static function auditOf(Device $device): array
    {
        $pairings = DevicePairing::query()->where('device_id', $device->id)->pluck('id')->map(fn ($id) => (string) $id);

        return \App\Core\Audit\PlatformAuditLog::query()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('target_type', 'device')->where('target_id', $device->public_id))
                ->orWhere(fn ($q) => $q->where('target_type', 'device_pairing')->whereIn('target_id', $pairings)))
            ->orderByDesc('created_at')->limit(50)
            ->get(['action', 'actor_type', 'actor_id', 'severity', 'diff_before', 'diff_after', 'created_at'])
            ->map(fn ($l) => ['action' => $l->action, 'actor_type' => $l->actor_type, 'actor_id' => $l->actor_id, 'severity' => $l->severity,
                'before' => $l->diff_before, 'after' => $l->diff_after, 'at' => $l->created_at])->all();
    }

    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['user_code' => ['required', 'string', 'max:20']]);
        $pairing = $this->ops->lookup($this->operator($request), (string) $request->input('user_code'));

        return $pairing === null
            ? response()->json(['error' => 'unknown_or_expired_code'], 404)
            : response()->json(['pairing' => ['id' => $pairing->id, 'declared' => $pairing->declared_info, 'auth_mode' => $pairing->auth_mode, 'expires_at' => $pairing->expires_at]]);
    }

    public function approve(Request $request, DevicePairing $pairing): JsonResponse
    {
        $input = $request->validate([
            'user_code' => ['required', 'string', 'max:20'], 'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:100'], 'application_key' => ['required', 'string', 'max:60'],
            'capabilities' => ['array'], 'capabilities.*' => ['string', 'max:80'], 'device_id' => ['nullable', 'string', 'size:26'],
            'auth_mode' => ['required', 'string', 'in:browser_cookie,native_bearer'],   // ADR-967.2 : explicit acknowledgement
            // ADR-967.5 : the operator states that the code matches the screen in front of them — enforced HERE, not only
            // by a disabled button (a QR code or a link can be photographed or forwarded : RFC 8628 §5.4)
            'code_confirmed' => ['accepted'],
            // Mission 2 (owner) : the display profile chosen at the pairing — the screen starts with it, no second journey
            'profile' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $operator = $this->operator($request);
        if (! $this->ops->confirmsPairing($pairing, $input['user_code'])) {
            return response()->json(['error' => PlatformDeviceOperations::REFUSED_CODE], 422);
        }
        if ($refusal = $this->ops->freshFactorRefusal($operator, $input['code'])) {
            return response()->json(['error' => $refusal], $refusal === PlatformDeviceOperations::REFUSED_FACTOR_LOCKED ? 429 : 422);
        }
        $this->recordStepUp($request, $operator);
        $repair = isset($input['device_id']) ? Device::query()->where('public_id', $input['device_id'])->firstOrFail() : null;
        if (! empty($input['profile'])) {
            // Mission 2 (owner) : the profile chosen at the pairing travels with the approval (presentation only)
            $input['profile_id'] = $input['application_key'] === \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::KEY
                ? \App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()->where('public_id', $input['profile'])->value('id') : null;
            if ($input['profile_id'] === null) {
                return response()->json(['error' => 'refused', 'message' => 'Unknown display profile.'], 422);
            }
        }

        return $this->attempt(fn () => ['pairing' => ['id' => $this->ops->approve($operator, $pairing, $input, $repair)->id, 'status' => 'approved']]);
    }

    public function deny(Request $request, DevicePairing $pairing): JsonResponse
    {
        $request->validate(['user_code' => ['required', 'string', 'max:20']]);
        if (! $this->ops->confirmsPairing($pairing, (string) $request->input('user_code'))) {
            return response()->json(['error' => PlatformDeviceOperations::REFUSED_CODE], 422);
        }
        $this->ops->deny($this->operator($request), $pairing);

        return response()->json(['pairing' => ['id' => $pairing->id, 'status' => 'denied']]);
    }

    public function suspend(Request $request, string $publicId): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();

        return $this->attempt(fn () => ['device' => self::present($this->ops->suspend($this->operator($request), $device, (string) $request->input('reason')))]);
    }

    public function revoke(Request $request, string $publicId): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:300'], 'code' => ['required', 'string', 'max:32']]);
        $operator = $this->operator($request);
        if ($refusal = $this->ops->freshFactorRefusal($operator, (string) $request->input('code'))) {
            return response()->json(['error' => $refusal], $refusal === PlatformDeviceOperations::REFUSED_FACTOR_LOCKED ? 429 : 422);
        }
        $this->recordStepUp($request, $operator);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();

        return $this->attempt(fn () => ['device' => self::present($this->ops->revoke($operator, $device, (string) $request->input('reason')))]);
    }

    public function transfer(Request $request, string $publicId): JsonResponse
    {
        $request->validate(['operator_id' => ['required', 'integer'], 'code' => ['required', 'string', 'max:32']]);
        $operator = $this->operator($request);
        if ($refusal = $this->ops->freshFactorRefusal($operator, (string) $request->input('code'))) {
            return response()->json(['error' => $refusal], $refusal === PlatformDeviceOperations::REFUSED_FACTOR_LOCKED ? 429 : 422);
        }
        $this->recordStepUp($request, $operator);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        $new = PlatformUser::query()->findOrFail((int) $request->input('operator_id'));

        return $this->attempt(fn () => ['device' => self::present($this->ops->transfer($operator, $device, $new))]);
    }

    /** ADR-967.8 — PUT /devices/{id}/capabilities : fresh second factor, then the same grant rules as an approval. */
    public function capabilities(Request $request, string $publicId): JsonResponse
    {
        $request->validate(['capabilities' => ['present', 'array', 'max:100'], 'capabilities.*' => ['string', 'max:80'], 'code' => ['nullable', 'string', 'max:32'],
            'application_key' => ['sometimes', 'nullable', 'string', 'max:60'], // LC-1.3 : change the application without re-pairing
            // Mission 2 (owner, ChatGPT GO A) : the display profile is chosen WITH the indicators, in one confirmed operation
            'profile' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $operator = $this->operator($request);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        // LC-2/LC-3 (owner) : the second factor is asked ONLY when the change extends access (another application, an added
        // capability) ; a code given is always verified. The lifecycle re-decides on the locked row (FreshFactorRequired).
        // Mission 2 (owner) : an extension also accepts a RECENT strong authentication of this operator in this session
        // (RecentStepUp, 15 min, strict). Allowed HERE ONLY : pairing, transfer and revocation always ask for a fresh code.
        // The operator's CURRENT permissions are re-checked by the lifecycle whatever the proof.
        $verified = false;
        if (filled($request->input('code'))) {
            if ($refusal = $this->ops->freshFactorRefusal($operator, (string) $request->input('code'))) {
                return response()->json(['error' => $refusal], $refusal === PlatformDeviceOperations::REFUSED_FACTOR_LOCKED ? 429 : 422);
            }
            $this->recordStepUp($request, $operator);
            $verified = true;
        } elseif ($request->hasSession() && RecentStepUp::holds($request->session(), $operator, 'platform')) {
            $verified = true;
        }

        $setProfile = $request->has('profile');
        $profileId = null;
        if ($setProfile && filled($request->input('profile'))) {
            $profileId = \App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()->where('public_id', $request->input('profile'))->value('id');
            if ($profileId === null) {
                return response()->json(['error' => 'refused', 'message' => 'Unknown display profile.'], 422);
            }
        }

        // atomic : the profile is never recorded if the indicators are refused (and the other way round). The profile
        // itself grants nothing — the indicators are those validated here, checked against the operator's permissions.
        return $this->attempt(fn () => ['device' => self::present(\Illuminate\Support\Facades\DB::transaction(function () use ($operator, $device, $request, $verified, $setProfile, $profileId) {
            $changed = $this->ops->changeCapabilities($operator, $device, (array) $request->input('capabilities', []), $request->input('application_key'), $verified);
            if ($setProfile) {
                $changed = app(\App\Modules\Platform\LiveCockpit\Profiles\CockpitProfiles::class)->present($operator, $changed, true, $profileId, []);
            }

            return $changed;
        }))]);
    }

    private function attempt(callable $act): JsonResponse
    {
        try {
            return response()->json($act());
        } catch (\App\Core\Devices\FreshFactorRequired) {
            return response()->json(['error' => 'fresh_factor_required'], 422);
        } catch (\DomainException $e) {
            return response()->json(['error' => 'refused', 'message' => $e->getMessage()], 422);
        }
    }

    private function recordStepUp(Request $request, PlatformUser $operator): void
    {
        if ($request->hasSession()) {
            RecentStepUp::record($request->session(), $operator, 'platform');
        }
    }

    private function operator(Request $request): PlatformUser
    {
        return $request->user('platform');
    }

    /** Never a token, a hash or a code. */
    private static function present(Device $d, bool $supervisionReliable = true): array
    {
        return ['id' => $d->public_id, 'name' => $d->name, 'kind' => $d->kind, 'auth_mode' => $d->auth_mode, 'status' => $d->status, 'application' => $d->application_key,
            'capabilities' => $d->capabilities, 'responsible_user_id' => $d->responsible_user_id, 'approved_at' => $d->approved_at,
            'last_seen_at' => $d->last_seen_at, 'presence' => \App\Core\Devices\DevicePresence::of($d->last_seen_at, $supervisionReliable), 'app_version' => $d->app_version,
            'display' => \App\Modules\Platform\LiveCockpit\LiveCockpitDisplayLayout::of($d), // LC-2/LC-3 : layout within the grant
            'config_version' => (int) $d->config_version, 'applied_config_version' => $d->applied_config_version, 'telemetry' => $d->telemetry, 'suspend_reason' => $d->suspend_reason, 'revoked_at' => $d->revoked_at];
    }
}
