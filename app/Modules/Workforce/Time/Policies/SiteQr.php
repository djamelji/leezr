<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Workforce\WorkLocation;

/**
 * ADR-870 — printed site QR code: `{locationId}.{hmac}` signed with the app key and the site's own secret.
 * Regenerating the secret invalidates the previous poster. Scanning it proves the place (no GPS needed).
 */
final class SiteQr
{
    public static function token(WorkLocation $site): string
    {
        return $site->id.'.'.self::sign($site);
    }

    /** The site of the token, only within the given company and only if the signature matches the current secret. */
    public static function resolve(int $companyId, ?string $token): ?WorkLocation
    {
        if (! $token || ! preg_match('/^(\d+)\.([a-f0-9]{64})$/', $token, $m)) {
            return null;
        }
        $site = WorkLocation::withoutGlobalScopes()->where('company_id', $companyId)->where('id', (int) $m[1])->where('enabled', true)->first();

        return $site && $site->qr_secret && hash_equals(self::sign($site), $m[2]) ? $site : null;
    }

    private static function sign(WorkLocation $site): string
    {
        return hash_hmac('sha256', $site->company_id.'|'.$site->id.'|'.$site->qr_secret, (string) config('app.key'));
    }
}
