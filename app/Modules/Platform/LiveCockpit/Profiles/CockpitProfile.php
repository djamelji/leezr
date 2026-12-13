<?php

namespace App\Modules\Platform\LiveCockpit\Profiles;

use App\Core\Devices\Models\Device;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ADR-967.12 (LC-4) — a shared display profile (presentation only). */
class CockpitProfile extends Model
{
    use HasUlids;

    protected $table = 'platform_cockpit_profiles';

    protected $fillable = ['name', 'native_key', 'settings', 'created_by', 'updated_by'];

    protected $casts = ['settings' => 'array'];

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class, 'profile_id');
    }
}
