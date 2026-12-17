<?php

namespace App\Modules\Workforce\Signature\Providers\Contracts;

use App\Modules\Workforce\Signature\Models\SignatureRequest;

/**
 * DOC-SIGN-01 — capability of a provider that keeps its OWN copy of the envelope (its signing page, its reminders) :
 * a request cancelled in Leezr must be cancelled there too, otherwise the signer could still sign at the provider.
 * An adapter without this capability (internal engine) has nothing to propagate : the local revocation is the whole truth.
 */
interface CancelsEnvelopeRemotely
{
    /** True when a remote envelope exists for this request — from its stored state (reference issued), never from the current configuration. */
    public function hasRemoteEnvelope(SignatureRequest $request): bool;

    /** True when the provider can be reached right now (configuration present). False ≠ « nothing to cancel ». */
    public function canCancelRemotely(): bool;

    /**
     * Cancels the envelope at the provider. MUST throw when the provider did not confirm (timeout, 5xx, refusal, missing
     * configuration, no envelope) :
     * a cancellation is never reported as propagated without the provider's confirmation.
     */
    public function cancelEnvelope(SignatureRequest $request, ?string $reason): void;
}
