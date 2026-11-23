<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class WebhookDelivery extends Model
{
    use BelongsToCompany;

    protected $table = 'webhook_deliveries';

    protected $fillable = ['company_id', 'webhook_subscription_id', 'domain_event_id', 'attempt', 'status', 'status_code', 'error', 'next_retry_at', 'delivered_at', 'dead_lettered_at'];

    protected $casts = ['next_retry_at' => 'datetime', 'delivered_at' => 'datetime', 'dead_lettered_at' => 'datetime'];

    public function subscription(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(WebhookSubscription::class, 'webhook_subscription_id');
    }

    public function event(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Core\Live\DomainEvent::class, 'domain_event_id');
    }
}
