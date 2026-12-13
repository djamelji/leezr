<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\DataExport\CompanyDataExport;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-974.8 (P1c-5.9) — a one-time ticket lets the BROWSER download a volume natively (streamed to disk, never held in
 * page memory), through a plain form POST : the token travels in the request body, never in a URL — so never in an
 * access log, a Referer or the history. It is only a pass for one transfer, never an authorisation : its consumption
 * replays every check (DownloadAdmission) and still requires the same authenticated session.
 *
 * 256 random bits ; only its SHA-256 is stored ; bound to the user, the session, the company, the export, the
 * published attempt and the volume ; valid `ticket_ttl` seconds (60) ; consumed by ONE atomic update (a replay, a
 * concurrent second consumption, another session or another person finds nothing). Expired or consumed tickets are
 * removed by the existing prune (CompanyDataExportService::pruneExpired).
 */
final class DownloadTickets
{
    public static function issue(CompanyDataExport $export, string $volume, int $userId, Session $session): array
    {
        $token = Str::random(64);
        $expires = now()->addSeconds((int) config('company_lifecycle.export.download.ticket_ttl', 60));
        DB::table('company_data_export_download_tickets')->insert(['token_hash' => hash('sha256', $token), 'company_id' => $export->company_id,
            'company_data_export_id' => $export->id, 'attempt' => (int) $export->attempt, 'volume' => $volume, 'user_id' => $userId,
            'session_hash' => self::sessionHash($session), 'expires_at' => $expires, 'created_at' => now()]);

        return [$token, $expires];
    }

    /** the consumed ticket, or null (unknown, expired, already consumed, another person / session / company) */
    public static function consume(string $token, int $userId, int $companyId, Session $session): ?object
    {
        if (! preg_match('/^[A-Za-z0-9]{64}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $taken = DB::table('company_data_export_download_tickets')->where('token_hash', $hash)->whereNull('consumed_at')->where('expires_at', '>', now())
            ->where('user_id', $userId)->where('company_id', $companyId)->where('session_hash', self::sessionHash($session))
            ->update(['consumed_at' => now()]);

        return $taken === 1 ? DB::table('company_data_export_download_tickets')->where('token_hash', $hash)->first() : null;
    }

    public static function prune(): int
    {
        return DB::table('company_data_export_download_tickets')
            ->where(fn ($q) => $q->where('expires_at', '<=', now())->orWhereNotNull('consumed_at'))->delete();
    }

    private static function sessionHash(Session $session): string
    {
        return hash('sha256', 'download-ticket|'.$session->getId());
    }
}
