<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\DataExport\CompanyDataExport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-974.8 (P1c-5.9) — how many archive streams may run at once : per export, per company and in total (each one
 * holds an HTTP worker for the whole transfer). Limits from company_lifecycle.export.download (provisional, to be
 * confronted with the PHP-FPM pool).
 *
 *  - Admission is atomic : one short transaction locks the single gate row, reclaims the dead, counts, inserts. Two
 *    concurrent admissions can never both take the last slot. No transaction stays open during the transfer.
 *  - A running stream refreshes its row (heartbeat) ; a row not refreshed for `stale_seconds` is the trace of a process
 *    that died (killed, crashed) : the next admission reclaims it. A stream whose row was reclaimed while it was in fact
 *    still alive (a client so slow it starved its own heartbeat) STOPS at its next chunk : the limit is never exceeded
 *    by an expiry.
 *  - Released at the end, on an interruption, on an error (finally).
 */
final class DownloadSlots
{
    /** @return string|array{status: int, reason: string, retry_after: int} the slot token, or the refusal */
    public static function acquire(CompanyDataExport $export, int $userId): string|array
    {
        $cfg = (array) config('company_lifecycle.export.download', []);
        $stale = now()->subSeconds((int) ($cfg['stale_seconds'] ?? 300));

        return DB::transaction(function () use ($export, $userId, $cfg, $stale) {
            DB::table('company_data_export_stream_gate')->where('id', 1)->lockForUpdate()->first();
            DB::table('company_data_export_streams')->where('heartbeat_at', '<', $stale)->delete(); // the dead
            $live = DB::table('company_data_export_streams');
            if ((clone $live)->where('company_data_export_id', $export->id)->count() >= (int) ($cfg['per_export'] ?? 2)
                || (clone $live)->where('company_id', $export->company_id)->count() >= (int) ($cfg['per_company'] ?? 4)
                || (clone $live)->count() >= (int) ($cfg['global'] ?? 16)) {
                return ['status' => 429, 'reason' => 'too_many_downloads', 'retry_after' => (int) ($cfg['retry_after'] ?? 30)];
            }
            $token = Str::random(32);
            DB::table('company_data_export_streams')->insert(['token' => $token, 'company_id' => $export->company_id, 'company_data_export_id' => $export->id,
                'user_id' => $userId, 'started_at' => now(), 'heartbeat_at' => now()]);

            return $token;
        });
    }

    /** false : the slot was reclaimed (presumed dead) — the stream must stop */
    public static function heartbeat(string $token): bool
    {
        // MySQL counts CHANGED rows : a refresh within the same second changes nothing — existence decides, not the count
        DB::table('company_data_export_streams')->where('token', $token)->update(['heartbeat_at' => now()]);

        return DB::table('company_data_export_streams')->where('token', $token)->exists();
    }

    public static function release(string $token): void
    {
        DB::table('company_data_export_streams')->where('token', $token)->delete();
    }
}
