<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * ADR-870 — a PUNCTUAL position captured at clock time only (never a track), rounded, with its zone verdict;
 * purged at `purge_after` (Market retention). Coordinates are readable only with `workforce.time_geo_view`, logged.
 */
class TimeEntryPosition extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_time_entry_positions';

    protected $fillable = ['company_id', 'time_entry_id', 'event', 'latitude', 'longitude', 'accuracy_m', 'zone_status', 'work_location_id', 'device_at', 'received_at', 'purge_after'];

    protected $casts = ['device_at' => 'datetime', 'received_at' => 'datetime', 'purge_after' => 'date', 'accuracy_m' => 'integer'];
}
