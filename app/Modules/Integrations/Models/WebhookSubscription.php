<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class WebhookSubscription extends Model
{
    use BelongsToCompany;

    protected $table = 'webhook_subscriptions';

    protected $fillable = ['company_id', 'integration_connection_id', 'url', 'events', 'secret', 'status', 'failure_count', 'created_by'];

    protected $casts = ['events' => 'array', 'failure_count' => 'integer'];

    protected $hidden = ['secret'];
}
