<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationSyncRun extends Model
{
    use BelongsToCompany;

    protected $table = 'integration_sync_runs';

    protected $fillable = ['company_id', 'integration_connection_id', 'flow', 'trigger', 'status', 'idempotency_key', 'counts', 'plan', 'started_by', 'started_at', 'finished_at'];

    protected $casts = ['counts' => 'array', 'plan' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(IntegrationSyncItem::class, 'integration_sync_run_id');
    }
}
