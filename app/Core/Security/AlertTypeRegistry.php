<?php

namespace App\Core\Security;

/**
 * ADR-129: Closed registry of security alert types.
 *
 * Each alert type defines a threshold, window (seconds), and severity.
 * The SecurityDetector uses this registry to determine when to raise alerts.
 */
final class AlertTypeRegistry
{
    /**
     * @var array<string, array{threshold: int, window: int, severity: string, description: string}>
     */
    private const TYPES = [
        'suspicious.login_attempts' => [
            'threshold' => 10,
            'window' => 300,      // 5 minutes
            'severity' => 'high',
            'description' => 'More than 10 failed login attempts in 5 minutes.',
        ],
        'mass.role_changes' => [
            'threshold' => 5,
            'window' => 120,      // 2 minutes
            'severity' => 'medium',
            'description' => 'More than 5 role changes in 2 minutes.',
        ],
        'abnormal.module_toggling' => [
            'threshold' => 3,
            'window' => 600,      // 10 minutes
            'severity' => 'medium',
            'description' => 'More than 3 module enable/disable cycles in 10 minutes.',
        ],
        'excessive.stream_connections' => [
            'threshold' => 10,
            'window' => 300,      // 5 minutes
            'severity' => 'high',
            'description' => 'More than 10 SSE connection attempts in 5 minutes.',
        ],
        'rapid.permission_flips' => [
            'threshold' => 3,
            'window' => 600,      // 10 minutes
            'severity' => 'medium',
            'description' => 'More than 3 permission changes in 10 minutes.',
        ],
        'bulk.member_removal' => [
            'threshold' => 5,
            'window' => 300,      // 5 minutes
            'severity' => 'high',
            'description' => 'More than 5 member removals in 5 minutes.',
        ],
        'unauthorized.access_pattern' => [
            'threshold' => 20,
            'window' => 300,      // 5 minutes
            'severity' => 'high',
            'description' => 'More than 20 forbidden responses in 5 minutes.',
        ],
        // ADR-967.1 — Device Manager
        'device.refresh_reuse' => [
            'threshold' => 0,     // a single reuse of a consumed refresh token is a compromise
            'window' => 3600,
            'severity' => 'critical',
            'description' => 'A consumed device refresh token was presented again : the device was suspended.',
        ],
        'device.pairing_bruteforce' => [
            'threshold' => 10,
            'window' => 600,      // 10 minutes
            'severity' => 'high',
            'description' => 'More than 10 wrong device pairing codes in 10 minutes.',
        ],
        // ADR-967.3 — availability : raised once per episode by the devices sweep (SecurityDetector::raiseEpisode), resolved
        // automatically when the device is back ; threshold / window unused for episode alerts
        'device.offline' => [
            'threshold' => 0,
            'window' => 600,
            'severity' => 'medium',
            'description' => 'An active device sent no heartbeat for longer than the alert delay.',
        ],
        // Mission 2 closing lot 5 — a device on battery, measured fresh (DeviceBattery) : one open alert per device,
        // the worse replacing the lighter, resolved automatically when charging or back above the threshold
        'device.battery_low' => [
            'threshold' => 0,
            'window' => 600,
            'severity' => 'low',
            'description' => 'A device not charging reported a battery level under 20 %.',
        ],
        'device.battery_critical' => [
            'threshold' => 0,
            'window' => 600,
            'severity' => 'medium',
            'description' => 'A device not charging reported a battery level under 5 %.',
        ],
        'device.offline_mass' => [
            'threshold' => 0,
            'window' => 600,
            'severity' => 'high',
            'description' => 'A large share of the supervised devices sent no heartbeat during the same period.',
        ],
        'realtime.event_flood' => [
            'threshold' => 1000,
            'window' => 300,      // 5 minutes
            'severity' => 'critical',
            'description' => 'Event flood detected — auto kill switch activated.',
        ],
    ];

    public static function get(string $type): ?array
    {
        return self::TYPES[$type] ?? null;
    }

    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public static function all(): array
    {
        return self::TYPES;
    }
}
