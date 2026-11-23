<?php

namespace App\Modules\Integrations\Api;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Integrations\Models\ApiClient;
use App\Modules\Integrations\Models\ApiToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-871 — service accounts of the public API. A scope can only be granted by an administrator who holds its
 * backing permission (never more than oneself); sensitive scopes need a written reason; the token is shown ONCE and
 * stored as a SHA-256 hash; rotation keeps the old token valid for an overlap period; revocation is immediate.
 */
final class ApiClientService
{
    public const MAX_CLIENTS = ['starter' => 1, 'pro' => 5, 'business' => 20]; // D-8 proposal

    /** @return array{0: ApiClient, 1: string} the client and its plain token (shown once) */
    public function create(Company $company, User $admin, string $name, array $scopes, ?string $reason = null, ?array $ips = null): array
    {
        $scopes = array_values(array_unique($scopes));
        $errors = [];
        if ($scopes === []) {
            $errors['scopes'] = __('integrations.scopes_required');
        }
        foreach ($scopes as $s) {
            if (! ApiScopes::exists($s)) {
                $errors['scopes'] = __('integrations.unknown_scope', ['scope' => $s]);
            } elseif (! $admin->hasCompanyPermission($company, ApiScopes::CATALOG[$s]['permission'])) {
                $errors['scopes'] = __('integrations.scope_beyond_rights', ['scope' => $s]); // never delegate more than one holds
            }
        }
        if (collect($scopes)->contains(fn ($s) => ApiScopes::exists($s) && ApiScopes::sensitive($s)) && trim((string) $reason) === '') {
            $errors['sensitive_reason'] = __('integrations.sensitive_reason_required');
        }
        $max = self::MAX_CLIENTS[$company->plan_key] ?? 1;
        if (ApiClient::query()->where('company_id', $company->id)->where('status', 'active')->count() >= $max) {
            $errors['name'] = __('integrations.client_quota', ['max' => $max]);
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($company, $admin, $name, $scopes, $reason, $ips) {
            $client = ApiClient::query()->create(['company_id' => $company->id, 'name' => trim($name), 'scopes' => $scopes, 'status' => 'active',
                'allowed_ips' => $ips ?: null, 'sensitive_reason' => $reason, 'created_by' => $admin->id]);
            $plain = $this->issue($client);
            $this->audit($company, 'api_client.created', $client->id, ['name' => $client->name, 'scopes' => $scopes]);

            return [$client, $plain];
        });
    }

    /** New token; the previous ones stay valid `overlapHours` then expire (no hard cut for the integrator). */
    public function rotate(ApiClient $client, int $overlapHours = 24): string
    {
        return DB::transaction(function () use ($client, $overlapHours) {
            ApiToken::query()->where('api_client_id', $client->id)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()->addHours($overlapHours)))
                ->update(['expires_at' => now()->addHours($overlapHours)]);
            $plain = $this->issue($client);
            $this->audit(Company::query()->where('id', $client->company_id)->first(), 'api_client.rotated', $client->id, ['overlap_hours' => $overlapHours]);

            return $plain;
        });
    }

    public function revoke(ApiClient $client): void
    {
        DB::transaction(function () use ($client) {
            $client->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            ApiToken::query()->where('api_client_id', $client->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->audit(Company::query()->where('id', $client->company_id)->first(), 'api_client.revoked', $client->id, []);
        });
    }

    private function issue(ApiClient $client): string
    {
        $plain = 'lzr_live_'.Str::random(40);
        ApiToken::query()->create(['api_client_id' => $client->id, 'token_hash' => hash('sha256', $plain), 'prefix' => substr($plain, 0, 13)]);

        return $plain;
    }

    private function audit(?Company $company, string $action, int $id, array $after): void
    {
        if ($company) {
            try {
                app(AuditLogger::class)->logCompany($company->id, 'integrations.'.$action, 'api_client', (string) $id, ['diffAfter' => $after]);
            } catch (\Throwable) {
            }
        }
    }
}
