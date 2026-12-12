<?php

namespace App\Core\Devices\Models;

use App\Core\Devices\DeviceStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-967 — a machine identity. NEVER a user : not Authenticatable, no Sanctum token, no permission check of its own
 * through a guard. Its rights are the closed list of capabilities granted at approval (DeviceCapabilities).
 *
 * V1 devices belong to the Platform : no company_id, no tenant global scope (BelongsToCompany is deliberately absent).
 */
class Device extends Model
{
    use HasUlids;

    protected $table = 'platform_devices';

    protected $fillable = [
        'owner_scope', 'name', 'kind', 'auth_mode', 'status', 'application_key', 'capabilities', 'profile_id', 'config_overrides',
        'config_version', 'approved_by', 'approved_at', 'responsible_user_id', 'last_seen_at', 'last_ip', 'app_version', 'platform_info',
        'suspend_reason', 'revoked_at', 'revoked_by', 'revoke_reason', 'telemetry', 'applied_config_version', 'offline_alert_id',
    ];

    protected $casts = [
        'capabilities' => 'array', 'config_overrides' => 'array', 'platform_info' => 'array', 'telemetry' => 'array',
        'approved_at' => 'datetime', 'last_seen_at' => 'datetime', 'revoked_at' => 'datetime',
        'config_version' => 'integer',
    ];

    public const KINDS = ['web', 'android', 'embedded'];

    /** The ULID lives in public_id ; the numeric id stays the internal key. */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class, 'device_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(DeviceSession::class, 'device_id');
    }

    public function isUsable(): bool
    {
        return $this->status === DeviceStatus::ACTIVE && $this->revoked_at === null;
    }

    public function hasCapability(string $capability): bool
    {
        return $this->isUsable() && in_array($capability, $this->capabilities ?? [], true);
    }
}
