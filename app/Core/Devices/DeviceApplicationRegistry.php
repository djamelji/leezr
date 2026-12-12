<?php

namespace App\Core\Devices;

use App\Core\Devices\Contracts\DeviceApplication;

/**
 * ADR-967 — the client applications declared in config('devices.applications'). Closed at boot : nothing registers an
 * application at runtime, so a configuration or a request can never invent one.
 */
final class DeviceApplicationRegistry
{
    /** @var array<string, DeviceApplication>|null */
    private ?array $applications = null;

    /** @return array<string, DeviceApplication> */
    public function all(): array
    {
        if ($this->applications === null) {
            $this->applications = [];
            foreach (config('devices.applications', []) as $class) {
                $app = app($class);
                if (! $app instanceof DeviceApplication) {
                    throw new \LogicException("$class does not implement ".DeviceApplication::class);
                }
                if (isset($this->applications[$app->key()])) {
                    throw new \LogicException("Device application key « {$app->key()} » declared twice.");
                }
                $this->applications[$app->key()] = $app;
            }
        }

        return $this->applications;
    }

    public function find(string $key): ?DeviceApplication
    {
        return $this->all()[$key] ?? null;
    }

    public function get(string $key): DeviceApplication
    {
        return $this->find($key) ?? throw new \DomainException("Unknown device application « $key ».");
    }
}
