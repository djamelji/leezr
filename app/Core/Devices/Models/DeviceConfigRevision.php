<?php

namespace App\Core\Devices\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-967.11 (DM-4) — one recorded version of a device's configuration (append-only). */
class DeviceConfigRevision extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'platform_device_config_revisions';

    protected $guarded = ['id'];

    protected $casts = ['capabilities' => 'array', 'config_overrides' => 'array', 'config_version' => 'integer', 'created_at' => 'datetime'];
}
