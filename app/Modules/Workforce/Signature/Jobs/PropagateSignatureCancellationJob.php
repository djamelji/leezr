<?php

namespace App\Modules\Workforce\Signature\Jobs;

use App\Modules\Workforce\Signature\Services\SignatureProviderCancellation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * DOC-SIGN-01 — tells the provider that a request was cancelled in Leezr, after the local commit. One attempt per run :
 * the outcome (confirmed, or the error and the next attempt) is recorded on the request by SignatureProviderCancellation,
 * which never throws ; the hourly `workforce:signature-expire` run retries what is still pending.
 */
class PropagateSignatureCancellationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $companyId, public readonly int $signatureRequestId) {}

    public function handle(SignatureProviderCancellation $cancellation): void
    {
        $cancellation->attempt($this->companyId, $this->signatureRequestId);
    }
}
