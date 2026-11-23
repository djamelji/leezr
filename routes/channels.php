<?php

use App\Core\Live\LiveAudience;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use Illuminate\Support\Facades\Broadcast;

/*
 * ADR-868 — private channels of the living core. Every subscription is re-authorised from real rights:
 * an active membership of THAT company, and the permission for permission channels. Events carry no personal data.
 */
$member = fn ($user, int $companyId): bool => Membership::where('company_id', $companyId)->where('user_id', $user->id)->whereNull('suspended_at')->exists();

Broadcast::channel('user.{userId}', fn ($user, int $userId) => (int) $user->id === $userId);

Broadcast::channel('company.{companyId}', fn ($user, int $companyId) => $member($user, $companyId));

Broadcast::channel('company.{companyId}.p.{perm}', function ($user, int $companyId, string $perm) use ($member) {
    if (! $member($user, $companyId)) {
        return false;
    }
    $company = Company::query()->where('id', $companyId)->first();
    $permission = collect(\App\Company\RBAC\CompanyPermission::pluck('key'))->first(fn ($k) => LiveAudience::permChannel($k) === $perm);

    return $company && $permission && $user->hasCompanyPermission($company, $permission);
});

// Presence: who is looking at the same view (name only, never what they type). View → required permission.
Broadcast::channel('company.{companyId}.view.{view}', function ($user, int $companyId, string $view) use ($member) {
    $required = ['planning' => 'workforce.view', 'employee' => 'workforce.view', 'leave' => 'workforce.view', 'cockpit' => 'workforce.view'];
    $base = explode('-', $view)[0];
    if (! $member($user, $companyId) || ! isset($required[$base])) {
        return false;
    }
    $company = Company::query()->where('id', $companyId)->first();

    return $company && $user->hasCompanyPermission($company, $required[$base])
        ? ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name) ?: $user->email]
        : false;
});
