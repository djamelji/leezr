<?php

namespace App\Core\Billing\Disputes;

use Illuminate\Database\Eloquent\Model;

/** ADR-971 — the history of the provider events received for a dispute (applied or recorded as older). */
class BillingDisputeEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['dispute_id', 'provider_event_id', 'event_type', 'status', 'applied', 'received_at'];

    protected function casts(): array
    {
        return ['applied' => 'boolean', 'received_at' => 'datetime'];
    }
}
