<?php

namespace App\Core\Devices\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-967.3 — connection EPISODE of a device (not the life of a token) : opened by the first heartbeat after a silence,
 * closed by silence (timeout, ended_at = last heartbeat), suspension / revocation / re-pairing. One open session at most.
 * ADR-967.4 : last_heartbeat_at = last proof of life ; ended_at = estimated loss ; closed_at = detection by Leezr.
 */
class DeviceSession extends Model
{
    protected $table = 'platform_device_sessions';

    public const END_REASONS = ['revoked', 'suspended', 'replaced', 'timeout', 'signed_out'];

    protected $fillable = ['device_id', 'started_at', 'last_heartbeat_at', 'ended_at', 'closed_at', 'end_reason', 'ip', 'app_version'];

    protected $casts = ['started_at' => 'datetime', 'last_heartbeat_at' => 'datetime', 'ended_at' => 'datetime', 'closed_at' => 'datetime'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
