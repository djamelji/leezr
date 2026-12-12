<?php

namespace App\Core\Devices\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-967 — connection history of a device (one row per token family / connection, not per heartbeat). */
class DeviceSession extends Model
{
    protected $table = 'platform_device_sessions';

    public const END_REASONS = ['revoked', 'expired', 'signed_out', 'replaced'];

    protected $fillable = ['device_id', 'started_at', 'ended_at', 'end_reason', 'ip', 'app_version'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
