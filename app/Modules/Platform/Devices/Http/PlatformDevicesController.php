<?php

namespace App\Modules\Platform\Devices\Http;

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

    public function index(): JsonResponse
    {
        $devices = Device::query()->orderByDesc('id')->limit(200)->get()->map(fn (Device $d) => self::present($d));

        return response()->json(['devices' => $devices]);
    }

    public function show(string $publicId): JsonResponse
    {
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();

        return response()->json(['device' => self::present($device), 'sessions' => $device->sessions()->orderByDesc('started_at')->limit(50)
            ->get(['started_at', 'ended_at', 'end_reason', 'ip', 'app_version'])]);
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
        ]);
        $operator = $this->operator($request);
        if (! $this->ops->confirmsPairing($pairing, $input['user_code'])) {
            return response()->json(['error' => PlatformDeviceOperations::REFUSED_CODE], 422);
        }
        if ($refusal = $this->ops->freshFactorRefusal($operator, $input['code'])) {
            return response()->json(['error' => $refusal], $refusal === PlatformDeviceOperations::REFUSED_FACTOR_LOCKED ? 429 : 422);
        }
        $repair = isset($input['device_id']) ? Device::query()->where('public_id', $input['device_id'])->firstOrFail() : null;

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
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        $new = PlatformUser::query()->findOrFail((int) $request->input('operator_id'));

        return $this->attempt(fn () => ['device' => self::present($this->ops->transfer($operator, $device, $new))]);
    }

    private function attempt(callable $act): JsonResponse
    {
        try {
            return response()->json($act());
        } catch (\DomainException $e) {
            return response()->json(['error' => 'refused', 'message' => $e->getMessage()], 422);
        }
    }

    private function operator(Request $request): PlatformUser
    {
        return $request->user('platform');
    }

    /** Never a token, a hash or a code. */
    private static function present(Device $d): array
    {
        return ['id' => $d->public_id, 'name' => $d->name, 'kind' => $d->kind, 'auth_mode' => $d->auth_mode, 'status' => $d->status, 'application' => $d->application_key,
            'capabilities' => $d->capabilities, 'responsible_user_id' => $d->responsible_user_id, 'approved_at' => $d->approved_at,
            'last_seen_at' => $d->last_seen_at, 'presence' => \App\Core\Devices\DevicePresence::of($d->last_seen_at), 'app_version' => $d->app_version,
            'applied_config_version' => $d->applied_config_version, 'telemetry' => $d->telemetry, 'suspend_reason' => $d->suspend_reason, 'revoked_at' => $d->revoked_at];
    }
}
