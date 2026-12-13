<?php

namespace App\Modules\Core\DataExport;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Core\DataExport\Jobs\BuildCompanyDataExportJob;
use App\Notifications\DataExport\CompanyDataExportReadyNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-845 (Leezr 4.2 M8) — lifecycle of a full data export : request (one at a time, cooldown, under a row lock
 * on the company so two simultaneous requests cannot both pass), build (queued job of the existing queue
 * infrastructure — billing async untouched), expiry and pruning of the FILE, revocation by Platform.
 */
class CompanyDataExportService
{
    public function request(Company $company, User $user): CompanyDataExport
    {
        $export = DB::transaction(function () use ($company, $user) {
            Company::whereKey($company->id)->lockForUpdate()->first(); // serialises concurrent requests of one company
            // ADR-974.2 : an abandoned build (lease expired, or a historical RUNNING without lease past the job's lifetime) is
            // reconciled to FAILED first — atomically, on the token observed — so it never blocks a new request
            $this->reconcileAbandoned($company->id);
            // ADR-850 : a preparation older than the job's maximum duration is stale (worker lost) — it never blocks
            $busy = CompanyDataExport::where('company_id', $company->id)->whereIn('status', CompanyDataExport::IN_PROGRESS)
                ->where('created_at', '>', now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + 300))->exists();
            if ($busy) {
                throw ValidationException::withMessages(['export' => __('companyExport.already_running')]);
            }
            $cooldown = (int) config('company_lifecycle.export.cooldown_minutes');
            $recent = CompanyDataExport::where('company_id', $company->id)->where('created_at', '>', now()->subMinutes($cooldown))->exists();
            if ($recent) {
                throw ValidationException::withMessages(['export' => __('companyExport.cooldown', ['minutes' => $cooldown])]);
            }

            return CompanyDataExport::create(['company_id' => $company->id, 'requested_by_user_id' => $user->id, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
                'dispatch_token' => $token = self::newDispatchToken()]);
        });

        app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_REQUESTED, 'company_data_export', (string) $export->id, [
            'severity' => 'warning', 'metadata' => ['result' => 'requested'],
        ]);
        BuildCompanyDataExportJob::dispatch($export->id, $export->dispatch_token);

        return $export->fresh();
    }

    /** ADR-974.2 — the identity of the ONE delivery allowed to claim a request (a superseded or duplicated delivery cannot) */
    public static function newDispatchToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * ADR-974.2 (P1c-5.4b) — atomic claim : one UPDATE moves a PENDING request to RUNNING for ONE attempt (attempt + 1 =
     * fencing token, a unique owner, a lease). Only from PENDING : an expired RUNNING is never taken over (it is
     * reconciled to FAILED ; a new request regenerates). A delivery carrying a dispatch token claims only the request it
     * was dispatched for ; a legacy delivery (no token) only a legacy row (no token). Null : not ours to build.
     */
    public function claim(CompanyDataExport $export, ?string $dispatchToken = null): ?\App\Core\DataExtract\ExtractLease
    {
        $owner = \App\Core\DataExtract\ExtractLease::newOwner();
        $lease = (int) config('company_lifecycle.export.lease_seconds', 600);
        $at = now();
        $claimed = CompanyDataExport::whereKey($export->id)->where('status', CompanyDataExport::PENDING)
            ->when($dispatchToken !== null, fn ($q) => $q->where('dispatch_token', $dispatchToken), fn ($q) => $q->whereNull('dispatch_token'))
            ->update(['status' => CompanyDataExport::RUNNING, 'attempt' => DB::raw('attempt + 1'), 'lease_owner' => $owner,
                'lease_expires_at' => $at->copy()->addSeconds($lease), 'last_heartbeat_at' => $at, 'started_at' => $at]);
        if ($claimed !== 1) {
            return null;
        }
        // the token is read back ON our own identity : never the token of another attempt
        $attempt = CompanyDataExport::whereKey($export->id)->where('lease_owner', $owner)->where('status', CompanyDataExport::RUNNING)->value('attempt');
        if ($attempt === null) {
            return null;
        }

        return new \App\Core\DataExtract\ExtractLease($export->id, (int) $attempt, $owner, $lease,
            (int) config('company_lifecycle.export.lease_renew_seconds', 30), (int) config('company_lifecycle.export.deadline_seconds', 1740));
    }

    /** ADR-974.2 — the conditions of every write of an attempt : still RUNNING, its exact token and identity, lease not expired */
    private static function held(\Illuminate\Database\Eloquent\Builder $q, \App\Core\DataExtract\ExtractLease $lease, bool $unexpired = true): \Illuminate\Database\Eloquent\Builder
    {
        return $q->whereKey($lease->exportId)->where('status', CompanyDataExport::RUNNING)->where('attempt', $lease->attempt)->where('lease_owner', $lease->owner)
            ->when($unexpired, fn ($w) => $w->where('lease_expires_at', '>', now()));
    }

    /**
     * ADR-974.2 — an abandoned build becomes FAILED, never taken over : a RUNNING whose lease expired (owner dead), or a
     * historical RUNNING without lease older than the job's lifetime + margin (ADR-973 : 1800 + 15 s). Each transition is
     * atomic on the token OBSERVED (a new attempt or a publication in between makes it a no-op). Returns the count.
     */
    public function reconcileAbandoned(?int $companyId = null): int
    {
        $cutoff = now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS);
        $candidates = CompanyDataExport::where('status', CompanyDataExport::RUNNING)->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where(fn ($q) => $q->where('lease_expires_at', '<', now())->orWhere(fn ($l) => self::historicalStale($l, $cutoff)))
            ->get(['id', 'company_id', 'attempt', 'lease_expires_at']);
        $n = 0;
        foreach ($candidates as $c) {
            $n += $this->reconcileOne($c->id, (int) $c->attempt, $c->lease_expires_at === null) ? 1 : 0;
        }

        return $n;
    }

    /**
     * ADR-974.2 — ONE abandoned build to FAILED, atomically on what was OBSERVED : its token (a newer attempt in between
     * makes it a no-op), its expiry re-checked at the UPDATE (a renewal in between makes it a no-op).
     */
    public function reconcileOne(int $id, int $observedAttempt, bool $historical): bool
    {
        $cutoff = now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS);
        $done = CompanyDataExport::whereKey($id)->where('status', CompanyDataExport::RUNNING)->where('attempt', $observedAttempt)
            ->where(fn ($q) => $historical ? self::historicalStale($q, $cutoff) : $q->where('lease_expires_at', '<', now()))
            ->update(['status' => CompanyDataExport::FAILED, 'finished_at' => now(), 'error' => 'abandoned']);
        if ($done !== 1) {
            return false;
        }
        $c = CompanyDataExport::find($id);
        app(AuditLogger::class)->logCompany($c->company_id, AuditAction::COMPANY_DATA_EXPORT_FAILED, 'company_data_export', (string) $c->id, [
            'actorType' => 'system', 'actorId' => null, 'severity' => 'warning', 'metadata' => ['result' => 'failed', 'reason' => 'abandoned', 'attempt' => $observedAttempt],
        ]);

        return true;
    }

    /** a RUNNING row without lease (written before ADR-974.2) older than the job's lifetime : started_at, else created_at */
    private static function historicalStale($q, $cutoff)
    {
        return $q->whereNull('lease_expires_at')->where(fn ($t) => $t->where('started_at', '<', $cutoff)
            ->orWhere(fn ($c) => $c->whereNull('started_at')->where('created_at', '<', $cutoff)));
    }

    /**
     * ADR-974.2 — Laravel's failure of a DELIVERY (failed() on a freshly unserialised job : no token) : it may only close
     * a request that was never claimed (PENDING, attempt 0) AND that this very delivery was dispatched for. A RUNNING
     * request is never touched here (its own attempt or the reconciliation decides).
     */
    public function failUnclaimedDelivery(int $exportId, ?string $dispatchToken, string $reason = 'job_failed'): bool
    {
        $failed = CompanyDataExport::whereKey($exportId)->where('status', CompanyDataExport::PENDING)->where('attempt', 0)
            ->when($dispatchToken !== null, fn ($q) => $q->where('dispatch_token', $dispatchToken), fn ($q) => $q->whereNull('dispatch_token'))
            ->update(['status' => CompanyDataExport::FAILED, 'finished_at' => now(), 'error' => $reason]);
        if ($failed === 1) {
            $export = CompanyDataExport::find($exportId);
            app(AuditLogger::class)->logCompany($export->company_id, AuditAction::COMPANY_DATA_EXPORT_FAILED, 'company_data_export', (string) $export->id, [
                'actorType' => 'system', 'actorId' => null, 'severity' => 'warning', 'metadata' => ['result' => 'failed', 'reason' => $reason],
            ]);
        }

        return $failed === 1;
    }

    /**
     * ADR-974.4 (P1c-5.5) — a queued delivery : eligibility (still PENDING, dispatched for THIS delivery), then the machine
     * lock (one generation per machine, every environment), the initial capacity, and only then the claim (lease +
     * fencing, ADR-974.2 — the lock never replaces them). The lock is held until the attempt ends (published, failed or
     * cleaned up). A lock held by another generation defers this delivery (no claim, no attempt) ; a lock that cannot be
     * used fails the delivery explicitly (never continued without protection).
     */
    public function deliver(int $exportId, ?string $dispatchToken): void
    {
        $export = CompanyDataExport::with('company.market')->find($exportId);
        if (! $export || $export->status !== CompanyDataExport::PENDING || $export->dispatch_token !== $dispatchToken) {
            return; // revoked, published, superseded : this delivery has nothing to do
        }
        $lock = \App\Core\DataExtract\ExtractMachineLock::tryAcquire(); // ExtractLockUnavailable : the job fails, failed() closes the request
        if ($lock === null) {
            $this->deferDelivery($exportId, $dispatchToken);

            return;
        }
        try {
            try {
                \App\Core\DataExtract\ExtractCapacity::assert(Storage::disk($export->disk)->path('company-exports'), (int) config('company_lifecycle.export.volume_target_bytes'));
            } catch (\App\Core\DataExtract\ExtractLimitExceeded $e) {
                $this->failUnclaimedDelivery($exportId, $dispatchToken, $e->limit); // explicit, before any attempt

                return;
            }
            $this->build($export, $dispatchToken, true);
        } finally {
            $lock->release();
        }
    }

    /**
     * ADR-974.4 — a delivery that waits for the machine lock is REPLACED, not retried (tries=1 : a release() would fail it) :
     * in one transaction, the request's dispatch_token rotates (only if still PENDING with THIS delivery's token) and ONE
     * delayed delivery carrying the new token is queued. The old delivery becomes harmless (its token no longer claims nor
     * fails anything) ; a revoked or published request is never re-queued ; two waiting copies of a delivery cannot both
     * rotate (one UPDATE wins), so jobs never multiply. The rotation and the queued job commit TOGETHER : the database queue
     * must live on the request's own connection (refused otherwise — never a rotated token without its delivery).
     */
    public function deferDelivery(int $exportId, ?string $dispatchToken): bool
    {
        $job = new BuildCompanyDataExportJob($exportId, $next = self::newDispatchToken());
        $queue = config('queue.connections.'.($job->connection ?? config('queue.default')));
        $own = (new CompanyDataExport)->getConnectionName() ?? config('database.default');
        if (($queue['driver'] ?? null) !== 'database' || ($queue['connection'] ?? null ?: config('database.default')) !== $own) {
            // never a synchronous loop, never a token rotated in one transaction and its delivery queued outside it
            throw new \LogicException('a deferred delivery needs the database queue on the request\'s connection');
        }
        $delay = (int) config('company_lifecycle.export.lock_retry_seconds', 45) + random_int(0, (int) config('company_lifecycle.export.lock_retry_jitter_seconds', 15));

        return DB::connection($own)->transaction(function () use ($exportId, $dispatchToken, $next, $job, $delay) {
            $rotated = CompanyDataExport::whereKey($exportId)->where('status', CompanyDataExport::PENDING)->where('attempt', 0)
                ->when($dispatchToken !== null, fn ($q) => $q->where('dispatch_token', $dispatchToken), fn ($q) => $q->whereNull('dispatch_token'))
                ->update(['dispatch_token' => $next]);
            if ($rotated !== 1) {
                return false;
            }
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($job->delay($delay));

            return true;
        });
    }

    /** run by the job ; a crash marks the export failed (never left « running » forever) */
    public function build(CompanyDataExport $export, ?string $dispatchToken = null, bool $fromDelivery = false): void
    {
        // a queued delivery claims with ITS token (null = a pre-change job : historical rows only) ; a direct build
        // (console, tests) claims the request as it stands
        $lease = $this->claim($export, $fromDelivery ? $dispatchToken : ($dispatchToken ?? $export->dispatch_token));
        if ($lease === null) {
            return; // ADR-974.2 : a duplicate / superseded delivery, or not PENDING : nothing to do, nothing touched
        }
        $export->refresh();
        // P1c-3 bis : the archive is written in its RECIPIENT's language (ADR-813 rule, as every message to a user) — labels,
        // descriptions and LISEZMOI ; keys, codes and values never change. Restored after (the worker serves other jobs).
        $previous = app()->getLocale();
        $recipient = \App\Core\Models\User::find($export->recipient_user_id ?? $export->requested_by_user_id);
        app()->setLocale($recipient ? $recipient->preferredLocale() : \App\Core\Notifications\MailLocale::forCompany($export->company));
        try {
            $result = app()->make(CompanyDataExportBuilder::class, ['company' => $export->company])->build($export, $lease);
            $status = ($result['manifest']['outcome'] ?? 'complete') === 'complete' ? CompanyDataExport::READY : CompanyDataExport::PARTIAL;
            $lease->checkpoint(); // ADR-974.2 : before publication
            // ADR-974.2 (P1c-5.4b) — ONE transaction, one connection : the fenced transition (still RUNNING, this attempt's
            // token and identity, lease NOT expired at this very UPDATE — a revocation during the build wins, ADR-966.8),
            // then — only if it passed — the TenantStorage adoption (registry + counters) and the audit. A refused or failed
            // publication leaves no READY status, no reference, no registry row, no counted byte ; the attempt then removes
            // ITS own file. Nothing is adopted before the publication is known to be allowed.
            $published = DB::transaction(function () use ($export, $lease, $result, $status) {
                $delivered = self::held(CompanyDataExport::query(), $lease)->update(['status' => $status, 'path' => $result['path'],
                    'size_bytes' => array_sum(array_column($result['volumes'] ?? [['bytes' => $result['size']]], 'bytes')), 'manifest' => json_encode(self::storedManifest($result) + ($result['guarded'] ? ['guarded_datasets' => $result['guarded']] : [])
                        + (($result['self_scopes'] ?? []) ? ['self_scopes' => $result['self_scopes']] : [])
                        + (isset($result['document_provenance']) ? ['document_provenance' => $result['document_provenance'], 'delivered_documents' => $result['delivered_documents'] ?? []] : [])), 'finished_at' => now(),
                    'expires_at' => now()->addDays((int) config('company_lifecycle.export.ttl_days')), 'lease_expires_at' => null]);
                if ($delivered !== 1) {
                    return false;
                }
                // ADR-963 — an export lives until its TTL then is purged : a TEMPORARY file (registered, physically counted,
                // outside the commercial quota ; bounded by the TTL and the existing purge)
                // ADR-974.4 — every published file (data volumes, index) : recorded for THIS attempt and adopted, all or nothing
                foreach ($result['volumes'] ?? [['role' => 'data', 'number' => 1, 'name' => basename($result['path']), 'path' => $result['path'], 'bytes' => $result['size'], 'sha256' => hash_file('sha256', Storage::disk($export->disk)->path($result['path'])), 'entries' => 0]] as $v) {
                    \App\Core\DataExport\CompanyDataExportVolume::create(['company_data_export_id' => $export->id, 'attempt' => $lease->attempt,
                        'role' => $v['role'], 'number' => $v['number'], 'name' => $v['name'], 'disk' => $export->disk, 'path' => $v['path'],
                        'size_bytes' => $v['bytes'], 'sha256' => $v['sha256'], 'entries' => $v['entries']]);
                    app(\App\Core\Storage\TenantStorage::class)->adopt($export->company_id, $export->disk, $v['path'], 'exports',
                        \App\Core\Storage\StoragePurpose::Temporary, 'system');
                }
                app(AuditLogger::class)->logCompany($export->company_id, AuditAction::COMPANY_DATA_EXPORT_READY, 'company_data_export', (string) $export->id, [
                    'actorType' => 'system', 'actorId' => null,
                    'metadata' => ['result' => $status, 'missing' => $result['manifest']['missing'], 'files' => count($result['manifest']['files']), 'errors' => count($result['manifest']['errors']), 'size_bytes' => array_sum(array_column($result['volumes'] ?? [['bytes' => $result['size']]], 'bytes')), 'volumes' => count(array_filter($result['volumes'] ?? [1], fn ($v) => ($v['role'] ?? 'data') === 'data')), 'attempt' => $lease->attempt],
                ]);

                return true;
            });
            if (! $published) {
                $this->dropAttemptFiles($export->disk, $result); // this attempt's own, never published files

                return;
            }
            $export->refresh();
            // after the commit, by the ONE winning transition only : at most once (a stop between the commit and this send
            // loses the notice — the archive stays visible in the interface ; documented, ADR-974.2)
            try {
                ($export->recipient ?? $export->requester)?->notify(new CompanyDataExportReadyNotification($export->company->name, $export->expires_at, $status === CompanyDataExport::PARTIAL));
            } catch (\Throwable $e) {
                Log::warning('[company-export] ready notice not sent', ['export' => $export->id, 'error' => $e->getMessage()]);
            }
        } catch (ExportWithdrawn) {
            return; // revoked during the build : it stays revoked, nothing was kept
        } catch (\App\Core\DataExtract\LeaseLost) {
            return; // ADR-974.2 : no longer ours (reconciled, revoked, expired) : nothing published, nothing touched
        } catch (\Throwable $e) {
            if (isset($result['path']) && ! ($published ?? false)) {
                $this->dropAttemptFiles($export->disk, $result); // e.g. a failure inside the publication transaction (rolled back)
            }
            report($e);
            // the attempt declares ITS OWN failure (token + identity ; an expired lease may still be closed by its owner,
            // never by anyone else) — LeaseDeadline included
            if (self::held(CompanyDataExport::query(), $lease, false)
                ->update(['status' => CompanyDataExport::FAILED, 'finished_at' => now(), 'lease_expires_at' => null,
                    'error' => match (true) {
                        $e instanceof \App\Core\DataExtract\LeaseDeadline => 'deadline',
                        $e instanceof \App\Core\DataExtract\ExtractLimitExceeded => $e->limit, // ADR-974.4 : explicit, never truncated
                        default => mb_substr($e->getMessage(), 0, 500),
                    }]) === 0) {
                return; // revoked / reconciled meanwhile : it stays so
            }
            app(AuditLogger::class)->logCompany($export->company_id, AuditAction::COMPANY_DATA_EXPORT_FAILED, 'company_data_export', (string) $export->id, [
                'actorType' => 'system', 'actorId' => null, 'severity' => 'warning', 'metadata' => ['result' => 'failed', 'attempt' => $lease->attempt],
            ]);
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * deletes the archive FILES whose link expired ; rows stay (status expired) as a trace. Returns exports expired.
     * ADR-974.4 : the logical transition first (no access from that moment), then the physical release of each file
     * (idempotent ; a failed deletion stays a registered orphan, never accessible again — its volume row keeps the reference).
     */
    public function pruneExpired(): int
    {
        $removed = 0;
        CompanyDataExport::whereIn('status', CompanyDataExport::AVAILABLE)->where('expires_at', '<=', now())->each(function (CompanyDataExport $e) use (&$removed) {
            $path = $e->path;
            if (CompanyDataExport::whereKey($e->id)->whereIn('status', CompanyDataExport::AVAILABLE)->update(['status' => CompanyDataExport::EXPIRED, 'path' => null]) === 1) {
                $removed++;
            }
            $this->dropFiles($e, $path);
        });

        return $removed;
    }

    /** ADR-974.4 : revoked first (access closed at once), files released after — a physical failure never restores access */
    public function revoke(CompanyDataExport $export): void
    {
        $path = $export->path;
        $export->update(['status' => CompanyDataExport::REVOKED, 'path' => null, 'expires_at' => now()]);
        $this->dropFiles($export, $path);
    }

    /**
     * ADR-846 — exceptional export, step 1 : an operator records WHY, HOW the representative's authority was checked,
     * and WHICH company member receives the archive (an active member, never the operator). Nothing is built yet.
     */
    public function requestExceptional(Company $company, int $operatorId, int $recipientUserId, string $justification, string $authorityCheck): CompanyDataExport
    {
        $recipient = User::find($recipientUserId);
        $membership = $recipient?->membershipFor($company);
        if (! $membership || $membership->isSuspended()) {
            throw ValidationException::withMessages(['recipient_user_id' => __('companyExport.exceptional.recipient_invalid')]);
        }

        return DB::transaction(function () use ($company, $operatorId, $recipientUserId, $justification, $authorityCheck) {
            Company::whereKey($company->id)->lockForUpdate()->first();
            if (CompanyDataExport::where('company_id', $company->id)->whereIn('status', [CompanyDataExport::AWAITING_APPROVAL, ...CompanyDataExport::IN_PROGRESS])->exists()) {
                throw ValidationException::withMessages(['export' => __('companyExport.already_running')]);
            }

            return CompanyDataExport::create(['company_id' => $company->id, 'status' => CompanyDataExport::AWAITING_APPROVAL, 'disk' => 'local',
                'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL, 'recipient_user_id' => $recipientUserId, 'requested_by_platform_user_id' => $operatorId,
                'justification' => $justification, 'authority_check' => $authorityCheck]);
        });
    }

    /**
     * ADR-846 — step 2 : a SECOND operator approves. Refused to the requester himself, and refused while execution is
     * disabled (config company_lifecycle.exceptional_export.enabled — OFF until the authority check is validated).
     * Returns null when execution is disabled (nothing changes).
     */
    public function approveExceptional(CompanyDataExport $export, int $operatorId): ?CompanyDataExport
    {
        if ($export->status !== CompanyDataExport::AWAITING_APPROVAL) {
            throw ValidationException::withMessages(['export' => __('companyExport.exceptional.not_awaiting')]);
        }
        if ($export->requested_by_platform_user_id === $operatorId) {
            throw ValidationException::withMessages(['export' => __('companyExport.exceptional.same_operator')]);
        }
        if (! config('company_lifecycle.exceptional_export.enabled')) {
            return null;
        }
        $export->update(['status' => CompanyDataExport::PENDING, 'approved_by_platform_user_id' => $operatorId, 'approved_at' => now(),
            'dispatch_token' => self::newDispatchToken()]);
        BuildCompanyDataExportJob::dispatch($export->id, $export->dispatch_token);

        return $export->fresh();
    }

    public function rejectExceptional(CompanyDataExport $export, int $operatorId): CompanyDataExport
    {
        if ($export->status !== CompanyDataExport::AWAITING_APPROVAL) {
            throw ValidationException::withMessages(['export' => __('companyExport.exceptional.not_awaiting')]);
        }
        $export->update(['status' => CompanyDataExport::REJECTED, 'approved_by_platform_user_id' => $operatorId, 'approved_at' => now()]);

        return $export->fresh();
    }

    /** ADR-974.4 — every published file of the export (its volume rows ; a historical export : its single path) */
    private function dropFiles(CompanyDataExport $e, ?string $legacyPath): void
    {
        $paths = \App\Core\DataExport\CompanyDataExportVolume::where('company_data_export_id', $e->id)->pluck('path')->all();
        if ($legacyPath) {
            $paths[] = $legacyPath;
        }
        foreach (array_unique($paths) as $path) {
            if (str_starts_with($path, 'company-exports/'.$e->company_id.'/')) {
                try {
                    app(\App\Core\Storage\TenantStorage::class)->release($e->disk, $path); // ADR-963 : deleted, then uncounted (idempotent)
                } catch (\Throwable $x) {
                    report($x); // an orphan for the secure cleanup (P1c-5.7) : the export is already closed
                }
            }
        }
    }

    /** an attempt's never-published files : its volumes / index, then its directory */
    private function dropAttemptFiles(string $disk, array $result): void
    {
        $fs = Storage::disk($disk);
        foreach ($result['volumes'] ?? [['path' => $result['path']]] as $v) {
            $fs->delete($v['path']);
        }
        $dir = dirname($result['path']);
        if (str_starts_with($dir, 'company-exports/') && $fs->files($dir) === []) {
            $fs->deleteDirectory($dir);
        }
    }

    /**
     * ADR-974.4 — what the request row keeps of the manifest. Single volume : unchanged (v2). Multi-volume : a synthesis
     * — the detailed manifest lives in index.zip — keeping what the download checks need (files of documents for
     * ArchiveConformity, outcome, missing, errors) ; the security proofs (guarded datasets, self scopes, provenance,
     * delivered documents) are added by the caller as before (they still grow with the documents : measured, P1c-5.9).
     */
    private static function storedManifest(array $result): array
    {
        $m = $result['manifest'];
        if (! ($result['multi'] ?? false)) {
            return $m;
        }

        return ['format_version' => $m['format_version'], 'company' => $m['company'] ?? null, 'generated_at' => $m['generated_at'] ?? null,
            'outcome' => $m['outcome'], 'missing' => $m['missing'], 'errors' => $m['errors'], 'exclusions' => $m['exclusions'] ?? [],
            'files' => array_values(array_map(fn ($f) => ['path' => $f['path']], array_filter($m['files'], fn ($f) => str_starts_with((string) ($f['path'] ?? ''), 'documents/')))),
            'files_total' => count($m['files']), 'volumes' => array_map(fn ($v) => ['number' => $v['number'], 'bytes' => $v['bytes']], $m['volumes']['data']),
            'detailed_manifest' => \App\Core\DataExtract\ExtractManifest::INDEX];
    }
}
