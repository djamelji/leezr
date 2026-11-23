<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationSyncConflict extends Model
{
    use BelongsToCompany;

    protected $table = 'integration_sync_conflicts';

    protected $fillable = ['company_id', 'integration_connection_id', 'resource_type', 'resource_id', 'diff', 'status', 'resolved_by', 'resolution'];

    protected $casts = ['diff' => 'array'];
}
