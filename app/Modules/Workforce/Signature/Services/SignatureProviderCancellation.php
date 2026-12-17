<?php

namespace App\Modules\Workforce\Signature\Services;

use App\Core\Tenancy\CompanyContext;
use App\Modules\Workforce\Signature\Jobs\PropagateSignatureCancellationJob;
use App\Modules\Workforce\Signature\Models\SignatureEvent;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\Providers\Contracts\CancelsEnvelopeRemotely;
use App\Modules\Workforce\Signature\Providers\SignatureProviderManager;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;

/**
 * DOC-SIGN-01 — propagation of a Leezr cancellation to the signature provider, with an HONEST state kept on the request
 * (`metadata.provider_cancellation`) :
 *
 *   not_required  the provider keeps no remote envelope (internal engine, sandbox) : the local revocation is the truth ;
 *   pending       to be told / retrying (attempts, last_error, next_attempt_at) ;
 *   confirmed     the provider confirmed the cancellation (event provider_cancel_confirmed) ;
 *   failed        still refused after MAX_ATTEMPTS : journalled (event + audit warning), shown as such ; no more automatic
 *                 attempts, HR retries from the signature drawer (POST …/{id}/provider-cancellation/retry, attempt(…, force)).
 * Automatic attempts : right after commit (queued job), then the hourly `workforce:signature-expire` run (retryDue).
 *
 * Locally the request is cancelled at once (links revoked, Leezr ceremony refused, late provider events ignored) : the
 * provider state only says whether the PROVIDER's own page is closed too. Never reported as confirmed without it.
 */
class SignatureProviderCancellation
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    public const MAX_ATTEMPTS = 5;

    /** at most this many due propagations per scheduler run (each one is an HTTP call) — the next run takes the rest */
    public const RETRY_BATCH = 50;

    /** minutes before the scheduler may take over the FIRST attempt (owned by the job queued after commit) */
    public const FIRST_ATTEMPT_GRACE_MINUTES = 5;

    /** minutes before attempt n+1 (index = attempts already made) */
    private const BACKOFF_MINUTES = [1 => 5, 2 => 30, 3 => 120, 4 => 720];

    public function __construct(private readonly SignatureEventRecorder $events) {}

    /**
     * Called inside the cancellation transaction, before save. Decided from the request's STORED state (its provider and
     * the reference the provider issued), never from the current configuration (round 2) : a request with a real remote
     * envelope stays « pending » until the provider confirms, even if the credentials are missing right now.
     * The first attempt belongs to the job queued after commit : next_attempt_at is set a few minutes ahead so the
     * scheduler's safety net does not fire at the same moment.
     */
    public function markPending(SignatureRequest $request): void
    {
        $request->metadata = array_merge($request->metadata ?? [], ['provider_cancellation' => $this->initialState($request)]);
    }

    /**
     * Two different answers are never confused (round 2) :
     *   not_required + reason  internal engine / sandbox / no reference issued : there is nothing at any provider ;
     *   pending + reason       a remote envelope exists ; `provider_not_configured` / `provider_unavailable` when it cannot be
     *                          reached right now — never confirmed nor not_required, retried, ends `failed` with that reason.
     */
    private function initialState(SignatureRequest $request): array
    {
        $pending = fn (?string $reason) => array_filter(['state' => 'pending', 'attempts' => 0, 'reason' => $reason,
            'next_attempt_at' => now()->addMinutes(self::FIRST_ATTEMPT_GRACE_MINUTES)->toIso8601String()], fn ($v) => $v !== null);
        $adapter = $this->adapter($request);
        if ($adapter === null) {
            $remote = ! empty($request->provider_reference) && $request->provider !== null && $request->provider !== \App\Modules\Workforce\Signature\Providers\Adapters\InternalSignatureAdapter::KEY;

            return $remote ? $pending('provider_unavailable') : ['state' => 'not_required', 'reason' => 'no_remote_envelope'];
        }
        if (! $adapter instanceof CancelsEnvelopeRemotely) {
            return ['state' => 'not_required', 'reason' => 'internal_engine'];
        }
        if (! $adapter->hasRemoteEnvelope($request)) {
            return ['state' => 'not_required', 'reason' => empty($request->provider_reference) ? 'no_remote_envelope' : 'sandbox'];
        }

        return $pending($adapter->canCancelRemotely() ? null : 'provider_not_configured');
    }

    /** Machine reason of an attempt that did not confirm. */
    private static function reasonOf(?object $adapter): string
    {
        if (! $adapter instanceof CancelsEnvelopeRemotely) {
            return 'provider_unavailable';
        }

        return $adapter->canCancelRemotely() ? 'provider_refused' : 'provider_not_configured';
    }

    /** Resolved WITHOUT the PROD guard of SignatureProviderManager::adapterFor : the question is only whether an envelope exists there. */
    private function adapter(SignatureRequest $request): ?object
    {
        $key = (string) ($request->provider ?? '');
        if ($key === '') {
            return null;
        }
        try {
            return app(SignatureProviderManager::class)->driver($key);
        } catch (\Throwable) {
            return null;
        }
    }

    public function dispatchAfterCommit(SignatureRequest $request): void
    {
        if (self::state($request) === 'pending') {
            PropagateSignatureCancellationJob::dispatch((int) $request->company_id, (int) $request->id)->afterCommit();
        }
    }

    public static function state(SignatureRequest $request): ?string
    {
        return $request->metadata['provider_cancellation']['state'] ?? null;
    }

    /** One attempt. Never throws on a provider error : the outcome is recorded on the request. Returns the resulting state. */
    public function attempt(int $companyId, int $requestId, bool $force = false): ?string
    {
        $allowed = $force ? ['pending', 'failed'] : ['pending'];
        // system job (no tenant bound) : the request is always read with ITS company, then handled inside that tenant
        $request = SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $requestId)->first();
        if (! $request || $request->status !== SignatureRequest::STATUS_CANCELLED) {
            return null;
        }
        $state = self::state($request);
        if (! in_array($state, $allowed, true)) {
            return $state;
        }

        return CompanyContext::runFor((int) $request->company_id, function () use ($request, $allowed) {
            $adapter = $this->adapter($request);
            $error = null;
            $reason = null;
            if (! $adapter instanceof CancelsEnvelopeRemotely) {
                $error = 'provider_unavailable';
            } else {
                try {
                    // outside any transaction : no row lock is held during the HTTP call
                    $adapter->cancelEnvelope($request, $request->cancelled_reason);
                } catch (\Throwable $e) {
                    $error = mb_substr($e->getMessage(), 0, 300);
                }
            }
            if ($error !== null) {
                $reason = self::reasonOf($adapter);
            }

            return DB::transaction(function () use ($request, $error, $reason, $allowed) {
                $locked = SignatureRequest::withoutGlobalScopes()->where('company_id', $request->company_id)->where('id', $request->id)->lockForUpdate()->first();
                $pc = $locked->metadata['provider_cancellation'] ?? [];
                // round 2 — another attempt (job, scheduler, HR retry) may have finished while this one waited for the
                // provider : re-checked UNDER the lock. A confirmation is never downgraded nor recorded twice ; a failure
                // decided meanwhile is not resumed by an automatic attempt.
                if (! in_array($pc['state'] ?? null, $allowed, true)) {
                    return $pc['state'] ?? null;
                }
                $attempts = (int) ($pc['attempts'] ?? 0) + 1;
                if ($error === null) {
                    $pc = ['state' => 'confirmed', 'attempts' => $attempts, 'confirmed_at' => now()->toIso8601String()];
                    $this->events->record($locked, SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED, ['actorType' => SignatureEvent::ACTOR_PROVIDER]);
                } elseif ($attempts >= self::MAX_ATTEMPTS) {
                    $pc = ['state' => 'failed', 'attempts' => $attempts, 'reason' => $reason, 'last_error' => $error, 'failed_at' => now()->toIso8601String()];
                    $this->events->record($locked, SignatureEvent::TYPE_PROVIDER_CANCEL_FAILED, ['actorType' => SignatureEvent::ACTOR_SYSTEM, 'payload' => ['error' => $error, 'reason' => $reason, 'attempts' => $attempts]]);
                    app(\App\Core\Audit\AuditLogger::class)->logCompany($locked->company_id, 'signature.provider_cancel_failed', 'signature_request', (string) $locked->id,
                        ['actorType' => 'system', 'severity' => 'warning', 'metadata' => ['provider' => $locked->provider, 'attempts' => $attempts, 'reason' => $reason, 'error' => $error]]);
                } else {
                    $pc = ['state' => 'pending', 'attempts' => $attempts, 'reason' => $reason, 'last_error' => $error,
                        'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES[$attempts] ?? 720)->toIso8601String()];
                }
                $locked->metadata = array_merge($locked->metadata ?? [], ['provider_cancellation' => $pc]);
                $locked->save();

                return $pc['state'];
            });
        });
    }

    /**
     * Scheduler safety net : attempts the pending propagations whose next attempt is due, at most $limit per run (oldest
     * first ; the next run takes the rest). One request failing (a DB error…) is reported and the others still run —
     * except a lost transaction (deadlock, lock wait, lost connection) inside an OUTER transaction : that work is gone,
     * continuing would write on a rolled-back transaction, so it is rethrown. Returns [attempted, confirmed].
     */
    public function retryDue(int $limit = self::RETRY_BATCH): array
    {
        $attempted = $confirmed = 0;
        $due = SignatureRequest::withoutGlobalScopes()->where('status', SignatureRequest::STATUS_CANCELLED)
            ->where('metadata->provider_cancellation->state', 'pending')
            ->where(fn ($q) => $q->whereNull('metadata->provider_cancellation->next_attempt_at')
                ->orWhere('metadata->provider_cancellation->next_attempt_at', '<=', now()->toIso8601String()))
            ->orderBy('id')->limit(max(1, $limit))->get(['id', 'company_id']);
        foreach ($due as $request) {
            $attempted++;
            try {
                if ($this->attempt((int) $request->company_id, (int) $request->id) === 'confirmed') {
                    $confirmed++;
                }
            } catch (\Throwable $e) {
                if (DB::transactionLevel() > 0 && ($this->causedByConcurrencyError($e) || $this->causedByLostConnection($e))) {
                    throw $e;
                }
                report($e);
            }
        }

        return [$attempted, $confirmed];
    }
}
