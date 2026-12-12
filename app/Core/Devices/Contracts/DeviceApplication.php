<?php

namespace App\Core\Devices\Contracts;

/**
 * ADR-967 — what a client application (Live Cockpit, time clock, workshop screen, ESP32 display…) declares to the
 * Device Manager. The Device Manager never knows what an application does : it only enforces this declaration.
 *
 * - capabilities : closed list ; each one names the permission an approver must hold to grant it. An application can
 *   not add a capability at runtime, and a configuration can never grant one (ChatGPT review F).
 * - configuration : plain data validated by Laravel rules. Never code, never a permission.
 */
interface DeviceApplication
{
    /** Stable key, e.g. "live_cockpit". */
    public function key(): string;

    /** Human label (translation key). */
    public function label(): string;

    /** Owner scopes this application can run in (V1 : ['platform']). @return list<string> */
    public function ownerScopes(): array;

    /** @return array<string, array{label: string, permission: string, group?: string}> capability => label + permission required to grant it (+ optional display group) */
    public function capabilities(): array;

    /** Laravel validation rules for the device configuration (profile + overrides). @return array<string, mixed> */
    public function configRules(): array;
}
