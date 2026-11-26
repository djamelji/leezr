<?php

namespace App\Core\Workforce;

use App\Core\Live\HasLockVersion;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-870 — a named time-tracking policy of a Company (mode A/B/C, channels, geolocation, validation). */
class TimePolicy extends Model
{
    use BelongsToCompany, HasLockVersion;

    protected $table = 'workforce_time_policies';

    public const MODES = ['A', 'B', 'C', 'D']; // D = acts only (independent / contractor), Lot 1
    public const CHANNELS = ['web', 'mobile', 'qr', 'kiosk', 'whatsapp', 'telegram'];
    public const GEO = ['off', 'conditional', 'required'];
    public const VALIDATION = ['auto', 'manager', 'hr'];

    protected $fillable = ['company_id', 'name', 'is_default', 'mode', 'acts_tracking', 'substitution', 'half_day_allowed', 'validation', 'channels',
        'geolocation', 'geo_justification', 'geo_radius_m', 'correction_delay_days', 'presence_rules', 'lock_version'];

    protected $casts = ['is_default' => 'boolean', 'acts_tracking' => 'boolean', 'half_day_allowed' => 'boolean', 'channels' => 'array', 'geo_radius_m' => 'integer',
        'correction_delay_days' => 'integer', 'presence_rules' => 'array', 'lock_version' => 'integer'];
}
