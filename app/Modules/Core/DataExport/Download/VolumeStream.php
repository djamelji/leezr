<?php

namespace App\Modules\Core\DataExport\Download;

use App\Core\DataExport\CompanyDataExport;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Contracts\Session\Session;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-974.8 (P1c-5.9) — serves one volume. The FINAL authorisation point is right before the first byte :
 *
 *   admission → open + verify (one handle, full SHA-256) → admission AGAIN (rights, state, revocation, expiry, attempt,
 *   step-up : what changed during the check is seen) → a stream slot → `started` → the bytes.
 *
 * Once admitted, a stream may finish : a revocation refuses every NEW request, it cannot recall bytes already sent
 * (documented limit). No database transaction is held during the transfer.
 *
 * Accounting (audit `company_export.downloaded`, metadata.result) : refused_* / unavailable / integrity_mismatch (no
 * byte sent, volume recorded as damaged, nothing deleted) → started → completed | interrupted | failed. « completed »
 * means the SERVER sent every byte of the verified file — never a proof that the browser saved it. download_count and
 * downloaded_at move on `completed` only (historical counters are not rewritten). A HEAD request is answered with the
 * headers only, after the same admission : never counted, never audited as a transfer, never a ticket consumed.
 */
final class VolumeStream
{
    /** bytes read and sent at a time (a test lowers it to observe a transfer chunk by chunk) */
    public static int $chunkBytes = 262144;

    /** seconds between two refreshes of the stream's slot (a test sets 0 : every chunk) */
    public static int $heartbeatSeconds = 10;

    /** test seam : whether the client went away (connection_aborted() in production) */
    public static ?\Closure $aborted = null;

    public static function serve(Company $company, User $user, CompanyDataExport $export, ?string $wanted, ?Session $session, bool $head = false): Response
    {
        // a first look (the documents are re-checked in full at the final point, before the first byte) ; HEAD answers
        // from this one alone : the full check, so it never tells anything to a person who could not download
        $first = DownloadAdmission::check($company, $user, $export, $wanted, $session, documents: $head);
        if (! isset($first['volume'])) {
            return self::refusal($first);
        }
        $volume = $first['volume'];
        $name = 'export-'.$company->slug.'-'.$export->created_at->format('Ymd')
            .($first['multi'] ? ($volume->role === 'index' ? '-index' : sprintf('-volume-%03d', $volume->number)) : '').'.zip';
        $headers = ['Content-Type' => 'application/zip', 'Content-Length' => (string) $volume->size_bytes, 'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'Accept-Ranges' => 'none'];
        if ($head) {
            return new Response('', 200, $headers);
        }
        $meta = ['by_recipient' => ! $user->isOwnerOf($company), 'size_bytes' => (int) $volume->size_bytes]
            + ($first['multi'] ? ['volume' => DownloadAdmission::auditVolume($volume)] : []);

        $file = VolumeFile::open($volume, (int) $company->id);
        if (in_array($file, VolumeFile::UNREACHABLE, true)) { // refused, never recorded as damaged ; signalled once, not per click
            $raised = UnreachableVolumeAlert::raise($company, $volume, $file);
            DownloadAdmission::audit($company, $export, ['result' => $file] + $meta, $raised ? 'critical' : 'warning');

            return self::refusal(match ($file) {
                // the storage may come back : a retry is worth it
                VolumeFile::STORAGE_UNAVAILABLE => ['status' => 503, 'reason' => $file, 'message' => __('companyExport.storage_unavailable')],
                // nothing at the path while the storage is there : no promise that waiting helps
                VolumeFile::MISSING => ['status' => 409, 'reason' => $file, 'message' => __('companyExport.volume_missing')],
                default => ['status' => 503, 'reason' => $file, 'message' => __('companyExport.volume_unreadable')],
            }, $file === VolumeFile::STORAGE_UNAVAILABLE ? ['Retry-After' => '60'] : []);
        }
        if (is_string($file)) {
            VolumeFile::markDamaged($volume, $file);
            DownloadAdmission::audit($company, $export, ['result' => $file] + $meta, 'critical');

            return self::refusal(['status' => 409, 'reason' => $file, 'message' => __('companyExport.archive_damaged')]);
        }
        // the final authorisation point : after the (possibly long) integrity check, before the first byte
        $fresh = CompanyDataExport::find($export->id);
        $last = $fresh ? DownloadAdmission::check($company, $user->fresh() ?? $user, $fresh, $wanted, $session) : ['status' => 410, 'reason' => 'expired', 'message' => __('companyExport.expired')];
        if (! isset($last['volume']) || $last['volume']->id !== $volume->id) {
            fclose($file->handle);

            return self::refusal(isset($last['volume']) ? ['status' => 410, 'reason' => 'expired', 'message' => __('companyExport.expired')] : $last);
        }
        $slot = DownloadSlots::acquire($export, (int) $user->id);
        if (is_array($slot)) {
            fclose($file->handle);
            DownloadAdmission::audit($company, $export, ['result' => 'refused_concurrency'] + $meta, 'info');

            return self::refusal($slot + ['message' => __('companyExport.too_many_downloads')], ['Retry-After' => (string) $slot['retry_after']]);
        }
        DownloadAdmission::audit($company, $export, ['result' => 'started'] + $meta);

        return new StreamedResponse(function () use ($file, $slot, $volume, $export, $company, $meta) {
            $outcome = 'interrupted';
            $sent = 0;
            $stopped = false; // the client went away, or the slot was reclaimed : never « completed », even after the last byte
            try {
                @set_time_limit(0);
                ignore_user_abort(true); // the end is observed (and audited), the client leaving is not a server error
                $h = hash_init('sha256');
                $beat = microtime(true);
                while (! feof($file->handle)) {
                    // possession and state are checked BEFORE an emission whenever due : a process resumed after a
                    // suspension longer than the interval re-checks before sending anything more (at most the chunk
                    // already in flight left before it) ; a reclaimed slot is never taken back
                    if (microtime(true) - $beat >= self::$heartbeatSeconds) {
                        $beat = microtime(true);
                        if (! DownloadSlots::heartbeat($slot)) {
                            $meta['stopped'] = 'slot_reclaimed';
                            $stopped = true;
                            break;
                        }
                        if (! CompanyDataExport::whereKey($export->id)->where('attempt', $export->attempt)->whereIn('status', CompanyDataExport::AVAILABLE)
                            ->where('expires_at', '>', now())->exists()) {
                            $meta['stopped'] = 'no_longer_available'; // revoked, expired or superseded during the transfer
                            $stopped = true;
                            break;
                        }
                    }
                    $chunk = fread($file->handle, self::$chunkBytes);
                    if ($chunk === false) {
                        break;
                    }
                    hash_update($h, $chunk);
                    echo $chunk;
                    flush();
                    $sent += strlen($chunk);
                    if ((self::$aborted ?? fn () => connection_aborted() === 1)()) {
                        $stopped = true;
                        break;
                    }
                }
                if (! $stopped && $sent === $file->size && feof($file->handle)) {
                    if (hash_equals(strtolower((string) $volume->sha256), hash_final($h))) {
                        $outcome = 'completed';
                    } else { // the inode changed during the transfer (outside the protocol) : recorded, never repaired
                        $outcome = 'failed';
                        VolumeFile::markDamaged($volume, 'modified_during_transfer');
                    }
                }
            } finally {
                fclose($file->handle);
                DownloadSlots::release($slot);
                if ($outcome === 'completed') {
                    CompanyDataExport::whereKey($export->id)->increment('download_count', 1, ['downloaded_at' => now()]);
                }
                DownloadAdmission::audit($company, $export, ['result' => $outcome, 'sent_bytes' => $sent] + $meta, $outcome === 'failed' ? 'critical' : 'warning');
            }
        }, 200, $headers);
    }

    private static function refusal(array $r, array $headers = []): Response
    {
        return response()->json(['message' => $r['message'], 'reason' => $r['reason']], $r['status'], $headers + ['Cache-Control' => 'no-store, private']);
    }
}
