<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationExternalId extends Model
{
    use BelongsToCompany;

    protected $table = 'integration_external_ids';

    protected $fillable = ['company_id', 'integration_connection_id', 'resource_type', 'resource_id', 'external_id', 'external_version', 'last_synced_hash'];

    protected $casts = [];
}
