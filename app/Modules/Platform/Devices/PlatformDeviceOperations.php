<?php

namespace App\Modules\Platform\Devices;

use App\Core\Auth\TwoFactorService;
use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceCapabilities;
use App\Core\Devices\DeviceLifecycle;
use App\Core\Devices\DevicePairingFlow;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use App\Core\Security\SecurityDetector;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.1 — what a Platform operator does on devices. Rights are checked by the routes (view_devices /
 * manage_devices) ; this class adds what the routes can not express :
 *
 * - FRESH second factor (current TOTP or one backup code ; 5 failures per 15 min, ADR-838) for approval, re-pairing
 *   (= reactivation, capability increase), revocation and transfer. Not for suspension (conservatory) nor denial.
 *   An operator without 2FA enabled can not perform these acts.
 * - PHYSICAL confirmation : approval and denial require the user code READ on the device, typed again, matching the
 *   pairing being decided (RFC 8628 §5.4 remote phishing).
 * - Capabilities capped by the operator's own rights (DeviceCapabilities::grant).
 */
final class PlatformDeviceOperations
{
    public const REFUSED_FACTOR = 'second_factor_required';

    public const REFUSED_FACTOR_LOCKED = 'too_many_attempts';

    public const REFUSED_CODE = 'code_mismatch';

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly DevicePairingFlow $pairing,
        private readonly DeviceLifecycle $lifecycle,
        private readonly DeviceCapabilities $capabilities,
    ) {}

    /** null when the fresh factor is valid ; otherwise the refusal reason. */
    public function freshFactorRefusal(PlatformUser $operator, ?string $code): ?string
    {
        if ($this->twoFactor->sensitiveRetryAfter($operator) > 0) {
            return self::REFUSED_FACTOR_LOCKED;
        }
        if (! $this->twoFactor->isEnabled($operator) || $code === null || $code === '' || ! $this->twoFactor->verify($operator, $code)) {
            $this->twoFactor->recordSensitiveFailure($operator);

            return self::REFUSED_FACTOR;
        }

        return null;
    }

    /** The pending request behind a typed code ; wrong codes are counted per operator (brute force alert). */
    public function lookup(PlatformUser $operator, string $typedCode): ?DevicePairing
    {
        $pairing = $this->pairing->pendingForUserCode($typedCode);
        if ($pairing === null) {
            SecurityDetector::check('device.pairing_bruteforce', 'platform_user:'.$operator->id, null, $operator->id);
        }

        return $pairing;
    }

    /** The typed code must designate exactly this pending request (physical confirmation). */
    public function confirmsPairing(DevicePairing $pairing, string $typedCode): bool
    {
        return $this->pairing->pendingForUserCode($typedCode)?->is($pairing) ?? false;
    }

    public function approve(PlatformUser $operator, DevicePairing $pairing, array $input, ?Device $repair): DevicePairing
    {
        return $this->pairing->approve($pairing, DeviceActor::operator($operator->id), $input['application_key'], $input['name'],
            $input['capabilities'] ?? [], fn (string $p) => $operator->hasPermission($p), $repair, $input['auth_mode'] ?? null, $input['profile_id'] ?? null);
    }

    public function deny(PlatformUser $operator, DevicePairing $pairing): void
    {
        $this->pairing->deny($pairing, DeviceActor::operator($operator->id));
    }

    public function suspend(PlatformUser $operator, Device $device, string $reason): Device
    {
        return $this->lifecycle->suspend($device, $reason, DeviceActor::operator($operator->id));
    }

    public function revoke(PlatformUser $operator, Device $device, string $reason): Device
    {
        return $this->lifecycle->revoke($device, $reason, DeviceActor::operator($operator->id));
    }

    /** ADR-967.8 — what the device may do, changed without re-pairing (operator AND responsible must cover the new set). */
    public function changeCapabilities(PlatformUser $operator, Device $device, array $capabilities, ?string $applicationKey = null, bool $factorVerified = false): Device
    {
        $responsible = PlatformUser::query()->find($device->responsible_user_id);

        return $this->lifecycle->changeCapabilities($device, $capabilities, DeviceActor::operator($operator->id), $this->capabilities,
            app(\App\Core\Devices\DeviceApplicationRegistry::class), fn (string $p) => $operator->hasPermission($p),
            fn (string $p) => $responsible !== null && $responsible->hasPermission($p), $applicationKey, $factorVerified);
    }

    /**
     * Mission 2 (owner, ChatGPT GO A) — the content of a screen and, when asked, its display profile, in ONE operation :
     * the profile is never recorded if the indicators are refused (and the other way round). The profile itself grants
     * nothing ; the indicators are those validated here, against the operator's permissions and the second factor.
     */
    public function changeContent(PlatformUser $operator, Device $device, array $capabilities, ?string $applicationKey, bool $factorVerified, bool $setProfile, ?string $profilePublicId): Device
    {
        $profileId = null;
        if ($setProfile && filled($profilePublicId)) {
            $profileId = \App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()->where('public_id', $profilePublicId)->value('id')
                ?? throw new \DomainException('Unknown display profile.');
        }

        return DB::transaction(function () use ($operator, $device, $capabilities, $applicationKey, $factorVerified, $setProfile, $profileId) {
            $changed = $this->changeCapabilities($operator, $device, $capabilities, $applicationKey, $factorVerified);

            return $setProfile ? app(\App\Modules\Platform\LiveCockpit\Profiles\CockpitProfiles::class)->present($operator, $changed, true, $profileId, []) : $changed;
        });
    }

    public function transfer(PlatformUser $operator, Device $device, PlatformUser $newResponsible): Device
    {
        if (! $newResponsible->hasPermission('manage_devices')) {
            throw new \DomainException('The new responsible operator must hold manage_devices.');
        }

        return $this->lifecycle->transferResponsibility($device, $newResponsible->id, DeviceActor::operator($operator->id), $this->capabilities,
            fn (string $p) => $newResponsible->hasPermission($p));
    }
}
