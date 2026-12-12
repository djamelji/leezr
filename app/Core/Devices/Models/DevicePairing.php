<?php

namespace App\Core\Devices\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-967 — one device authorization request (RFC 8628 style). Only hashes are stored : the device code stays on the
 * device, the user code is shown on its screen and confirmed by a Platform operator (flow implemented in DM-2).
 */
class DevicePairing extends Model
{
    protected $table = 'platform_device_pairings';

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const DENIED = 'denied';
    public const EXPIRED = 'expired';
    public const CONSUMED = 'consumed';

    protected $fillable = [
        'device_code_hash', 'user_code_hash', 'status', 'auth_mode', 'expires_at', 'interval', 'attempts', 'last_polled_at',
        'declared_info', 'approved_grant', 'request_ip', 'device_id', 'decided_by', 'decided_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime', 'last_polled_at' => 'datetime', 'decided_at' => 'datetime',
        'declared_info' => 'array', 'approved_grant' => 'array', 'attempts' => 'integer', 'interval' => 'integer',
    ];

    protected $hidden = ['device_code_hash', 'user_code_hash'];

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
