<?php

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class ApiIdempotencyKey extends Model
{
    protected $table = 'api_idempotency_keys';

    protected $fillable = ['api_client_id', 'key', 'body_hash', 'response_status', 'response_body', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];
}
