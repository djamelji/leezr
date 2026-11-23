<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class ApiClient extends Model
{
    use BelongsToCompany;

    protected $table = 'api_clients';

    protected $fillable = ['company_id', 'name', 'scopes', 'status', 'allowed_ips', 'sensitive_reason', 'created_by', 'last_used_at', 'revoked_at'];

    protected $casts = ['scopes' => 'array', 'allowed_ips' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function tokens(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ApiToken::class, 'api_client_id');
    }
}
