<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/** ADR-915 — one synchronisation of the convention catalogue with an official source (traceability). */
class ConventionSyncRun extends Model
{
    protected $fillable = ['source', 'market_key', 'status', 'stats', 'error', 'started_at', 'finished_at'];

    protected $casts = ['stats' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
