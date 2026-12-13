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
    /** @param  array{modules: list<string>}|null  $selection  ADR-982 (P2-c) : what was asked, already validated (ExtractSelection) ; null = complete */
    public function request(Company $company, User $user, ?array $selection = null): CompanyDataExport
    {
        $export = DB::transaction(function () use ($company, $user, $selection) {
            Company::whereKey($company->id)->lockForUpdate()->first(); // serialises concurrent requests of one company
            // ADR-974.2 : an abandoned build (lease expired, or a historical RUNNING without lease past the job's lifetime) is
            // reconciled to FAILED first — atomically, on the token observed — so it never blocks a new request
            $this->reconcileAbandoned($company->id);
            // ADR-850 : a preparation older than the job's maximum duration is stale (worker lost) — it never blocks
            $busy = CompanyDataExport::where('company_id', $company->id)->whereIn('status', CompanyDataExport::IN_PROGRESS)
                ->where(fn ($q) => $q->where('created_at', '>', now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + 300))
                    ->orWhere('recoveries', '>', 0)) // ADR-974.5 : a scheduled re-attempt is work in progress (a lost one is settled by the reconciliation)
                ->exists();
            if ($busy) {
                throw ValidationException::withMessages(['export' => __('companyExport.already_running')]);
            }
            $cooldown = (int) config('company_lifecycle.export.cooldown_minutes');
            $recent = CompanyDataExport::where('company_id', $company->id)->where('created_at', '>', now()->subMinutes($cooldown))->exists();
            if ($recent) {
                throw ValidationException::withMessages(['export' => __('companyExport.cooldown', ['minutes' => $cooldown])]);
            }

            // P2 : a member who is not the owner requests for themselves only (ORIGIN_MEMBER : their own permissions decide the content)
            $origin = $user->isOwnerOf($company) ? CompanyDataExport::ORIGIN_OWNER : CompanyDataExport::ORIGIN_MEMBER;

            return CompanyDataExport::create(['company_id' => $company->id, 'requested_by_user_id' => $user->id, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
                'origin' => $origin, 'selection' => $selection, 'dispatch_token' => $token = self::newDispatchToken()]);
        });

        app(AuditLogger::class)->logCompany($company->id, AuditAction::COMPANY_DATA_EXPORT_REQUESTED, 'company_data_export', (string) $export->id, [
            'severity' => 'warning', 'metadata' => ['result' => 'requested', 'origin' => $export->origin, 'selection' => $export->selection['modules'] ?? 'complete'],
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
                'lease_expires_at' => $at->copy()->addSeconds($lease), 'last_heartbeat_at' => $at, 'started_at' => $at, 'lock_deferred_at' => null]);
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
     * ADR-974.2 / 974.5 — builds whose possession is lost (lease expired, or a historical RUNNING without lease past the job's
     * lifetime) : each one goes through the canonical settle() — a new attempt while the recovery budget lasts, else FAILED.
     * Bounded batch (the frequent reconciliation reads only its candidates : index status + lease_expires_at).
     */
    public function reconcileAbandoned(?int $companyId = null, int $limit = 200): int
    {
        $cutoff = now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS);
        $candidates = CompanyDataExport::where('status', CompanyDataExport::RUNNING)->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->where(fn ($q) => $q->where('lease_expires_at', '<', now())->orWhere(fn ($l) => self::historicalStale($l, $cutoff)))
            ->orderBy('id')->limit($limit)->get(['id', 'company_id', 'attempt', 'lease_owner', 'lease_expires_at']);
        $n = 0;
        foreach ($candidates as $c) {
            $n += $this->reconcileOne($c->id, (int) $c->attempt, $c->lease_expires_at === null, $c->lease_owner, (int) $c->company_id) ? 1 : 0;
        }
        // ADR-974.5 — a scheduled re-attempt whose delivery is really GONE : never decided by elapsed time alone. Its job was
        // queued in the very transaction that scheduled it (database queue, same connection), so the queue table is the
        // proof : a job carrying its token — delayed, waiting, or reserved by a worker — means it is not lost. Only its
        // absence, checked INSIDE the guarded transition (atomic), settles it — bounded by the same budget. Without a database
        // queue on this connection no re-attempt was ever scheduled (settle refuses), and absence could not be proven : skipped.
        $own = (new CompanyDataExport)->getConnectionName() ?? config('database.default');
        if (self::queueOnConnection($own)) {
            $jobs = (string) (config('queue.connections.'.(\App\Core\Queue\QueueTopology::connectionFor('exports') ?? config('queue.default')).'.table') ?: 'jobs');
            $grace = now()->subSeconds(\App\Core\Queue\QueueTopology::MARGIN_SECONDS);
            foreach (CompanyDataExport::where('status', CompanyDataExport::PENDING)->where('recoveries', '>', 0)->where('updated_at', '<', $grace)
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))->orderBy('id')->limit($limit)->get(['id', 'recoveries', 'dispatch_token']) as $p) {
                $n += $this->settle($p->id, fn ($q) => $q->where('status', CompanyDataExport::PENDING)->where('recoveries', $p->recoveries)
                    ->where('dispatch_token', $p->dispatch_token)
                    ->whereNotExists(fn ($j) => $j->from($jobs)->where('payload', 'like', '%'.$p->dispatch_token.'%')),
                    'delivery_lost', true) !== 'none' ? 1 : 0;
            }
        }

        return $n;
    }

    /**
     * ADR-974.2 / 974.5 — one abandoned build, transitioned ONLY on what was observed (attempt, owner, still RUNNING, lease
     * still expired at this very UPDATE) : a renewal in between wins. Its private directory is recorded for a cleanup that
     * waits for proof that its process can no longer use it (machine lock).
     */
    public function reconcileOne(int $id, int $observedAttempt, bool $historical, ?string $owner = null, ?int $companyId = null): bool
    {
        $cutoff = now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS);
        $artifact = ($owner !== null && $companyId !== null) ? self::attemptDir($companyId, $id, $observedAttempt, $owner) : null;

        return $this->settle($id, fn ($q) => $q->where('status', CompanyDataExport::RUNNING)->where('attempt', $observedAttempt)
            ->when($owner !== null, fn ($w) => $w->where('lease_owner', $owner))
            ->where(fn ($w) => $historical ? self::historicalStale($w, $cutoff) : $w->where('lease_expires_at', '<', now())),
            'abandoned', true, $artifact) !== 'none';
    }

    /** the private directory of one attempt (CompanyDataExportBuilder) */
    public static function attemptDir(int $companyId, int $exportId, int $attempt, string $owner): string
    {
        return 'company-exports/'.$companyId.'/'.$exportId.'/a'.$attempt.'-'.substr(hash('sha256', $owner), 0, 16);
    }

    /**
     * ADR-974.5 (P1c-5.6) — THE canonical end of a failed attempt or delivery (own failure, abandoned build, failure before
     * any claim, lost delivery). In ONE transaction on the request's connection, and only if the row is still what the
     * caller observed ($observed) :
     *  - temporary failure and recovery budget left (max_attempts) : PENDING again with a NEW dispatch_token (the old
     *    delivery becomes harmless), lease cleared, recoveries + 1, and ONE delayed delivery queued in the same transaction
     *    (120 s then 600 s, + jitter) — the next attempt regenerates everything (no partial artefact is ever reused) ;
     *  - otherwise : FAILED with its stable code ; the recipient is told once, after the commit.
     * The interrupted attempt's directory ($artifact) is recorded, never deleted here. Returns retried | failed | none.
     */
    public function settle(int $exportId, \Closure $observed, string $code, bool $temporary, ?string $artifact = null): string
    {
        $max = max(1, (int) config('company_lifecycle.export.max_attempts', 3));
        $own = (new CompanyDataExport)->getConnectionName() ?? config('database.default');
        $requeue = self::queueOnConnection($own);
        $outcome = DB::connection($own)->transaction(function () use ($exportId, $observed, $code, $temporary, $artifact, $max, $requeue) {
            $row = $observed(CompanyDataExport::whereKey($exportId))->lockForUpdate()->first();
            if (! $row) {
                return 'none';
            }
            $artifacts = array_values(array_unique(array_filter([...((array) ($row->abandoned_artifacts ?? [])), $artifact])));
            $guard = fn () => $observed(CompanyDataExport::whereKey($exportId))->where('recoveries', $row->recoveries);
            if ($temporary && $requeue && $row->recoveries < $max - 1) {
                $token = self::newDispatchToken();
                if ($guard()->update(['status' => CompanyDataExport::PENDING, 'dispatch_token' => $token, 'recoveries' => $row->recoveries + 1,
                    'last_error' => $code, 'lease_owner' => null, 'lease_expires_at' => null, 'last_heartbeat_at' => null,
                    'abandoned_artifacts' => $artifacts ? json_encode($artifacts) : null]) !== 1) {
                    return 'none';
                }
                $delays = array_values((array) config('company_lifecycle.export.retry_delays', [120, 600]));
                $delay = (int) ($delays[$row->recoveries] ?? end($delays)) + random_int(0, (int) config('company_lifecycle.export.retry_jitter_seconds', 30));
                app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch((new BuildCompanyDataExportJob($exportId, $token))->delay($delay));
                app(AuditLogger::class)->logCompany($row->company_id, AuditAction::COMPANY_DATA_EXPORT_FAILED, 'company_data_export', (string) $exportId, [
                    'actorType' => 'system', 'actorId' => null, 'severity' => 'warning',
                    'metadata' => ['result' => 'retry_scheduled', 'reason' => $code, 'attempt' => $row->attempt, 'recovery' => $row->recoveries + 1, 'of' => $max - 1, 'delay_seconds' => $delay],
                ]);

                return 'retried';
            }
            if ($guard()->update(['status' => CompanyDataExport::FAILED, 'finished_at' => now(), 'lease_expires_at' => null, 'error' => $code, 'last_error' => $code,
                'abandoned_artifacts' => $artifacts ? json_encode($artifacts) : null]) !== 1) {
                return 'none';
            }
            app(AuditLogger::class)->logCompany($row->company_id, AuditAction::COMPANY_DATA_EXPORT_FAILED, 'company_data_export', (string) $exportId, [
                'actorType' => 'system', 'actorId' => null, 'severity' => 'warning',
                'metadata' => ['result' => 'failed', 'reason' => $code, 'attempt' => $row->attempt, 'recoveries' => $row->recoveries, 'temporary' => $temporary],
            ]);

            return 'failed';
        });
        if ($outcome === 'failed') { // after the commit, by the winning transition only
            $export = CompanyDataExport::with('company')->find($exportId);
            try {
                ($export?->recipient ?? $export?->requester)?->notify(new \App\Notifications\DataExport\CompanyDataExportFailedNotification((string) $export->company?->name));
            } catch (\Throwable $e) {
                Log::warning('[company-export] failure notice not sent', ['export' => $exportId, 'error' => $e->getMessage()]);
            }
        }

        return $outcome;
    }

    /** the database queue of the exports lives on this connection : a token rotation and its delivery commit together */
    private static function queueOnConnection(string $own): bool
    {
        $queue = config('queue.connections.'.(\App\Core\Queue\QueueTopology::connectionFor('exports') ?? config('queue.default')));

        return ($queue['driver'] ?? null) === 'database' && (($queue['connection'] ?? null) ?: config('database.default')) === $own;
    }

    /**
     * ADR-974.5 / 974.6 — the directories of interrupted attempts are deleted ONLY while the machine lock is held by the
     * caller (an attempt still alive, even suspended, holds it) — through the one cleanup engine (S1 : ownership checked,
     * one level, never a path followed as is). Deleted first, then forgotten (an interruption deletes again : idempotent).
     */
    public function cleanAbandonedArtifacts(CompanyDataExport $export, \App\Core\DataExtract\ExtractMachineLock $proof): int
    {
        return app(CompanyDataExportCleaner::class)->cleanAbandoned($export, $proof);
    }

    /**
     * The frequent reconciliation (company-exports:reconcile, every 5 minutes) : abandoned builds and lost re-attempts are
     * settled, then the secure cleanup runs (ADR-974.6 — S1 to S4 ; the physical sweeps only under the machine lock).
     * Dry-run : the candidates of both, nothing changed.
     */
    public function reconcile(int $limit = 200, bool $dryRun = false): array
    {
        $settled = $dryRun ? $this->settleCandidates($limit) : $this->reconcileAbandoned(null, $limit);
        $lock = \App\Core\DataExtract\ExtractMachineLock::tryAcquire();
        try {
            $cleanup = app(CompanyDataExportCleaner::class)->run($lock, $dryRun);
        } finally {
            $lock?->release();
        }

        return ['settled' => $settled, 'cleaned' => array_sum(array_column($cleanup['sources'], 'cleaned')), 'cleanup_deferred' => $lock === null,
            'dry_run' => $dryRun, 'cleanup' => $cleanup];
    }

    /** dry-run : the builds the reconciliation WOULD settle (nothing changed) */
    private function settleCandidates(int $limit): int
    {
        $cutoff = now()->subSeconds((new BuildCompanyDataExportJob(0))->timeout + \App\Core\Queue\QueueTopology::MARGIN_SECONDS);

        return CompanyDataExport::where('status', CompanyDataExport::RUNNING)
            ->where(fn ($q) => $q->where('lease_expires_at', '<', now())->orWhere(fn ($l) => self::historicalStale($l, $cutoff)))->limit($limit)->count();
    }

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
        // ADR-974.5 : a delivery lost (worker killed / timed out before its claim) or a disk short of space may succeed later
        // (temporary, within the recovery budget) ; an unusable lock is a configuration error (definitive)
        return $this->settle($exportId, fn ($q) => $q->where('status', CompanyDataExport::PENDING)
            ->when($dispatchToken !== null, fn ($w) => $w->where('dispatch_token', $dispatchToken), fn ($w) => $w->whereNull('dispatch_token')),
            $reason, in_array($reason, ['job_failed', 'insufficient_disk'], true)) !== 'none';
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
        try {
            $lock = \App\Core\DataExtract\ExtractMachineLock::tryAcquire();
        } catch (\App\Core\DataExtract\ExtractLockUnavailable $e) {
            report($e);
            $this->failUnclaimedDelivery($exportId, $dispatchToken, 'lock_unavailable'); // definitive : never continued without protection

            return;
        }
        if ($lock === null) {
            $this->deferDelivery($exportId, $dispatchToken);

            return;
        }
        try {
            $this->cleanAbandonedArtifacts($export, $lock); // ADR-974.5 : the lock is held — interrupted attempts can no longer use their files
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
            $rotated = CompanyDataExport::whereKey($exportId)->where('status', CompanyDataExport::PENDING)
                ->when($dispatchToken !== null, fn ($q) => $q->where('dispatch_token', $dispatchToken), fn ($q) => $q->whereNull('dispatch_token'))
                ->update(['dispatch_token' => $next, 'lock_deferred_at' => now()]);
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
                        + (isset($result['document_provenance']) ? ['document_provenance' => $result['document_provenance'], 'delivered_documents' => $result['delivered_documents'] ?? []] : [])
                        + (isset($result['dataset_rights']) ? ['dataset_rights' => $result['dataset_rights']] : [])), 'finished_at' => now(),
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
            // the attempt declares ITS OWN failure (token + identity ; an expired lease may still be closed by its owner, never
            // by anyone else) through the canonical settle() : a new attempt if the failure is temporary and budget is left
            ['code' => $code, 'temporary' => $temporary] = \App\Core\DataExtract\ExtractFailure::classify($e);
            $this->settle($export->id, fn ($q) => self::held($q, $lease, false), $code, $temporary);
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
        \App\Modules\Core\DataExport\Download\DownloadTickets::prune(); // ADR-974.8 : expired or consumed download tickets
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

    /**
     * ADR-974.4 : revoked first (access closed at once), files released after — a physical failure never restores access.
     * ADR-974.6 : a build running at that moment gets its attempt directory recorded in abandoned_artifacts IN THE SAME
     * write — its publication is refused from then on (fenced), it is never re-queued (not PENDING), every later delivery
     * finds nothing to claim ; its files are removed only once the machine lock proves it no longer uses them.
     */
    public function revoke(CompanyDataExport $export): void
    {
        $path = DB::transaction(function () use ($export) {
            $row = CompanyDataExport::whereKey($export->id)->lockForUpdate()->first();
            if (! $row) {
                return null;
            }
            $artifacts = (array) ($row->abandoned_artifacts ?? []);
            if ($row->status === CompanyDataExport::RUNNING && $row->attempt > 0 && $row->lease_owner !== null) {
                $dir = self::attemptDir($row->company_id, $row->id, (int) $row->attempt, $row->lease_owner);
                $artifacts = in_array($dir, $artifacts, true) ? $artifacts : [...$artifacts, $dir];
            }
            $path = $row->path;
            CompanyDataExport::whereKey($row->id)->update(['status' => CompanyDataExport::REVOKED, 'path' => null, 'expires_at' => now(),
                'lease_owner' => null, 'lease_expires_at' => null, 'abandoned_artifacts' => $artifacts ? json_encode(array_values($artifacts)) : null]);

            return $path;
        });
        $export->refresh();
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
                    // ADR-963 : deleted, then uncounted (idempotent) ; ADR-974.6 : the volume is marked released only then
                    if (app(\App\Core\Storage\TenantStorage::class)->release($e->disk, $path)) {
                        \App\Core\DataExport\CompanyDataExportVolume::where('company_data_export_id', $e->id)->where('path', $path)->whereNull('released_at')->update(['released_at' => now()]);
                    }
                } catch (\Throwable $x) {
                    report($x); // left to the secure cleanup (ADR-974.6 S2) : the export is already closed
                }
            }
        }
        foreach (array_unique(array_map('dirname', $paths)) as $dir) {
            if (preg_match(CompanyDataExportCleaner::ATTEMPT_DIR, $dir)) {
                CompanyDataExportBuilder::dropOwnedDirectory(Storage::disk($e->disk)->path($dir)); // only its marker left : gone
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
        if (preg_match(CompanyDataExportCleaner::ATTEMPT_DIR, $dir)) {
            CompanyDataExportBuilder::dropOwnedDirectory($fs->path($dir)); // empty but for its marker : both gone (never anything else)
        } elseif (str_starts_with($dir, 'company-exports/') && $fs->files($dir) === []) {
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
