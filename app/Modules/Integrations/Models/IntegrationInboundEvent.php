<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationInboundEvent extends Model
{
    use BelongsToCompany;

    protected $table = 'integration_inbound_events';

    protected $fillable = ['company_id', 'integration_connection_id', 'provider_event_id', 'type', 'signature_ok', 'received_at', 'processed_at', 'outcome'];

    protected $casts = ['signature_ok' => 'boolean', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
}
