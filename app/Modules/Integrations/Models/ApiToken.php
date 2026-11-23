<?php

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class ApiToken extends Model
{
    protected $table = 'api_tokens';

    protected $fillable = ['api_client_id', 'token_hash', 'prefix', 'expires_at', 'revoked_at', 'last_used_at'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];

    protected $hidden = ['token_hash'];

    public function client(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
