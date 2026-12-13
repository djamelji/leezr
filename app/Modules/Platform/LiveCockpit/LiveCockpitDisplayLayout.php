<?php

namespace App\Modules\Platform\LiveCockpit;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;

/**
 * LC-2/LC-3 (owner's UX correction) — security ≠ display. The CAPABILITIES of a screen say what it may read (changed
 * with a fresh second factor when they are extended). The LAYOUT says how the granted indicators are shown : their
 * order and the ones hidden. Arranging the layout extends nothing, so it needs no second factor — it stays behind the
 * authenticated session, manage_devices, CSRF, and is audited. Stored in `config_overrides.display` ; only keys the
 * device is granted are accepted, and a key withdrawn later simply drops out (never re-granted by the layout).
 */
final class LiveCockpitDisplayLayout
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The granted metric keys, in the operator's order, without the hidden ones. $inRegistryOrder : the default order.
     * ADR-967.11 : read from the EFFECTIVE configuration (defaults ← profile ← the device's own layout), normalised to
     * the grant.
     */
    public static function displayed(Device $device, array $inRegistryOrder): array
    {
        $layout = self::effective($device);
        $hidden = array_flip((array) ($layout['hidden'] ?? []));
        $order = array_values(array_intersect((array) ($layout['order'] ?? []), $inRegistryOrder));
        $rest = array_values(array_diff($inRegistryOrder, $order));

        return array_values(array_filter([...$order, ...$rest], fn ($k) => ! isset($hidden[$k])));
    }

    /** @return array{order: list<string>, hidden: list<string>} the layout the device actually applies */
    public static function effective(Device $device): array
    {
        return (array) (app(\App\Core\Devices\DeviceConfiguration::class)->effective($device)['display'] ?? ['order' => [], 'hidden' => []]);
    }

    /** The device's OWN layout (its override), as the operator set it. */
    public static function of(Device $device): array
    {
        $layout = (array) (($device->config_overrides ?? [])['display'] ?? []);

        return ['order' => array_values((array) ($layout['order'] ?? [])), 'hidden' => array_values((array) ($layout['hidden'] ?? []))];
    }

    public function change(PlatformUser $operator, Device $device, array $order, array $hidden): Device
    {
        [$before, $after] = DB::transaction(function () use ($operator, $device, $order, $hidden) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === DeviceStatus::REVOKED) {
                throw new \DomainException('A revoked device has no display.');
            }
            if ($locked->application_key !== LiveCockpitDeviceApplication::KEY) {
                throw new \DomainException('Only a Live Cockpit screen has an indicator layout.');
            }
            $granted = LiveCockpitDeviceApplication::metricKeys($locked->capabilities ?? []);
            $outside = array_values(array_diff([...$order, ...$hidden], $granted));
            if ($outside !== []) { // the layout never reaches beyond the grant
                throw new \DomainException('Not granted to this device : '.implode(', ', $outside));
            }
            $overrides = (array) ($locked->config_overrides ?? []);
            $before = self::of($locked);
            $after = ['order' => array_values(array_unique($order)), 'hidden' => array_values(array_unique($hidden))];
            if ($before === $after) {
                return [$before, $after];
            }
            $overrides['display'] = $after;
            $locked->forceFill(['config_overrides' => $overrides, 'config_version' => (int) $locked->config_version + 1])->save();
            \App\Core\Devices\DeviceConfigHistory::record($locked, \App\Core\Devices\DeviceActor::operator($operator->id), 'presentation');
            $device->setRawAttributes($locked->getAttributes(), true);

            return [$before, $after];
        });
        if ($before !== $after) {
            $this->audit->logPlatform(AuditAction::DEVICE_DISPLAY_CHANGED, 'device', $device->public_id, [
                ...\App\Core\Devices\DeviceActor::operator($operator->id)->auditOptions(), 'diffBefore' => $before, 'diffAfter' => $after, 'severity' => 'info',
            ]);
        }

        return $device;
    }
}
