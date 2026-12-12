<?php

namespace App\Core\Devices\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-967 — hashed device credential (access : short-lived ; refresh : single use, rotated within a family). */
class DeviceToken extends Model
{
    protected $table = 'platform_device_tokens';

    public const ACCESS = 'access';
    public const REFRESH = 'refresh';

    protected $fillable = ['device_id', 'type', 'auth_mode', 'token_hash', 'prefix', 'family_id', 'expires_at', 'family_expires_at', 'used_at', 'revoked_at', 'last_used_at', 'last_ip'];

    protected $casts = ['expires_at' => 'datetime', 'family_expires_at' => 'datetime', 'used_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];

    protected $hidden = ['token_hash'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }
}
