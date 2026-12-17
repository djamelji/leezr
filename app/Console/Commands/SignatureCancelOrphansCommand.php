<?php

namespace App\Console\Commands;

use App\Core\Tenancy\CompanyContext;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\UseCases\CancelSignatureRequestUseCase;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * DOC-SIGN-01 — repair of the data left by the bug : signature requests still active although their SOURCE was cancelled
 * before the fix (amendment cancelled, draft contract abandoned). Dry-run by default (counts per company) ; --apply cancels
 * them through the single cancellation path (system actor, reason kept, evidence + audit + live event + provider).
 * Never touches a completed / declined / expired request. Idempotent : a second run finds nothing.
 */
class SignatureCancelOrphansCommand extends Command implements Isolatable
{
    protected $signature = 'workforce:signature-cancel-orphans {--apply : Cancel them (default : dry run)}';

    protected $description = 'Cancel the signature requests still active on a cancelled amendment / abandoned draft contract (DOC-SIGN-01 repair).';

    public function handle(CancelSignatureRequestUseCase $cancel): int
    {
        $orphans = SignatureRequest::withoutGlobalScopes()->whereNotIn('status', SignatureRequest::TERMINAL_STATUSES)
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->where('subject_type', 'contract_amendment')->whereIn('subject_id', EmploymentContractAmendment::withoutGlobalScopes()
                    ->whereColumn('workforce_contract_amendments.company_id', 'workforce_signature_requests.company_id')
                    ->where('status', EmploymentContractAmendment::STATUS_CANCELLED)->select('id')))
                ->orWhere(fn ($c) => $c->where('subject_type', 'contract')->whereIn('subject_id', EmploymentContract::withoutGlobalScopes()
                    ->whereColumn('workforce_employment_contracts.company_id', 'workforce_signature_requests.company_id')
                    ->where('status', EmploymentContract::STATUS_CANCELLED)->select('id'))))
            ->orderBy('id')->get(['id', 'company_id', 'subject_type', 'subject_id']);

        $byCompany = $orphans->groupBy('company_id')->map->count()->all();
        if (! $this->option('apply')) {
            $this->info('[signature.orphans] '.json_encode(['dry_run' => true, 'found' => $orphans->count(), 'by_company' => $byCompany]));

            return self::SUCCESS;
        }

        $cancelled = 0;
        foreach ($orphans as $o) {
            $label = $o->subject_type === 'contract' ? 'Contrat abandonné' : 'Avenant annulé';
            $cancelled += CompanyContext::runFor((int) $o->company_id, fn () => $cancel->cancelActiveFor(
                (int) $o->company_id, null, [], $o->subject_type, (int) $o->subject_id, $label.' (réparation DOC-SIGN-01)',
            ));
        }
        $this->info('[signature.orphans] '.json_encode(['found' => $orphans->count(), 'cancelled' => $cancelled, 'by_company' => $byCompany]));

        return self::SUCCESS;
    }
}
