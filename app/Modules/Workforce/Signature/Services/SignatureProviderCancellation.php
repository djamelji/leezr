<?php

namespace App\Modules\Workforce\Signature\Services;

use App\Core\Tenancy\CompanyContext;
use App\Modules\Workforce\Signature\Jobs\PropagateSignatureCancellationJob;
use App\Modules\Workforce\Signature\Models\SignatureEvent;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\Providers\Contracts\CancelsEnvelopeRemotely;
use App\Modules\Workforce\Signature\Providers\SignatureProviderManager;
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
    public const MAX_ATTEMPTS = 5;

    /** minutes before attempt n+1 (index = attempts already made) */
    private const BACKOFF_MINUTES = [1 => 5, 2 => 30, 3 => 120, 4 => 720];

    public function __construct(private readonly SignatureEventRecorder $events) {}

    /** Called inside the cancellation transaction, before save. */
    public function markPending(SignatureRequest $request): void
    {
        $adapter = SignatureProviderManager::adapterFor($request->provider);
        $remote = $adapter instanceof CancelsEnvelopeRemotely && $adapter->hasRemoteEnvelope($request);
        $request->metadata = array_merge($request->metadata ?? [], ['provider_cancellation' => $remote
            ? ['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->toIso8601String()]
            : ['state' => 'not_required']]);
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

    /** One attempt. Never throws : the outcome is recorded on the request. Returns the resulting state. */
    public function attempt(int $companyId, int $requestId, bool $force = false): ?string
    {
        // system job (no tenant bound) : the request is always read with ITS company, then handled inside that tenant
        $request = SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $requestId)->first();
        if (! $request || $request->status !== SignatureRequest::STATUS_CANCELLED) {
            return null;
        }
        $state = self::state($request);
        if (! in_array($state, $force ? ['pending', 'failed'] : ['pending'], true)) {
            return $state;
        }

        return CompanyContext::runFor((int) $request->company_id, function () use ($request) {
            $adapter = SignatureProviderManager::adapterFor($request->provider);
            $error = null;
            if (! $adapter instanceof CancelsEnvelopeRemotely) {
                $error = 'provider_unavailable';
            } else {
                try {
                    $adapter->cancelEnvelope($request, $request->cancelled_reason);
                } catch (\Throwable $e) {
                    $error = mb_substr($e->getMessage(), 0, 300);
                }
            }

            return DB::transaction(function () use ($request, $error) {
                $locked = SignatureRequest::withoutGlobalScopes()->where('company_id', $request->company_id)->where('id', $request->id)->lockForUpdate()->first();
                $pc = $locked->metadata['provider_cancellation'] ?? [];
                $attempts = (int) ($pc['attempts'] ?? 0) + 1;
                if ($error === null) {
                    $pc = ['state' => 'confirmed', 'attempts' => $attempts, 'confirmed_at' => now()->toIso8601String()];
                    $this->events->record($locked, SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED, ['actorType' => SignatureEvent::ACTOR_PROVIDER]);
                } elseif ($attempts >= self::MAX_ATTEMPTS) {
                    $pc = ['state' => 'failed', 'attempts' => $attempts, 'last_error' => $error, 'failed_at' => now()->toIso8601String()];
                    $this->events->record($locked, SignatureEvent::TYPE_PROVIDER_CANCEL_FAILED, ['actorType' => SignatureEvent::ACTOR_SYSTEM, 'payload' => ['error' => $error, 'attempts' => $attempts]]);
                    app(\App\Core\Audit\AuditLogger::class)->logCompany($locked->company_id, 'signature.provider_cancel_failed', 'signature_request', (string) $locked->id,
                        ['actorType' => 'system', 'severity' => 'warning', 'metadata' => ['provider' => $locked->provider, 'attempts' => $attempts, 'error' => $error]]);
                } else {
                    $pc = ['state' => 'pending', 'attempts' => $attempts, 'last_error' => $error,
                        'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES[$attempts] ?? 720)->toIso8601String()];
                }
                $locked->metadata = array_merge($locked->metadata ?? [], ['provider_cancellation' => $pc]);
                $locked->save();

                return $pc['state'];
            });
        });
    }

    /** Scheduler safety net : attempts every pending propagation whose next attempt is due. Returns [attempted, confirmed]. */
    public function retryDue(): array
    {
        $attempted = $confirmed = 0;
        $due = SignatureRequest::withoutGlobalScopes()->where('status', SignatureRequest::STATUS_CANCELLED)
            ->where('metadata->provider_cancellation->state', 'pending')->orderBy('id')->get(['id', 'company_id', 'metadata']);
        foreach ($due as $request) {
            $next = $request->metadata['provider_cancellation']['next_attempt_at'] ?? null;
            if ($next !== null && now()->lt(\Carbon\Carbon::parse($next))) {
                continue;
            }
            $attempted++;
            if ($this->attempt((int) $request->company_id, (int) $request->id) === 'confirmed') {
                $confirmed++;
            }
        }

        return [$attempted, $confirmed];
    }
}
