<?php

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationSyncItem extends Model
{
    protected $table = 'integration_sync_items';

    protected $fillable = ['integration_sync_run_id', 'resource_ref', 'action', 'status', 'error_code', 'message'];

    protected $casts = [];
}
