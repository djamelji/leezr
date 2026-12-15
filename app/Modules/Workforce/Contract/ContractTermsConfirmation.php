<?php

namespace App\Modules\Workforce\Contract;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * C2 (ADR-907) — HR confirms what Leezr only PROPOSED for a contract older than C2 (its base full / part time, its
 * establishment of attachment). A confirmation fills an EMPTY term once and is audited ; it never changes a term the
 * contract already carries — changing a signed term is an amendment.
 */
final class ContractTermsConfirmation
{
    public function confirm(EmploymentContract $contract, array $terms, User $actor): EmploymentContract
    {
        return DB::transaction(function () use ($contract, $terms, $actor) {
            $c = EmploymentContract::withoutGlobalScopes()->where('company_id', $contract->company_id)->whereKey($contract->id)->lockForUpdate()->firstOrFail(); // tenant-bounded
            if (in_array($c->status, [EmploymentContract::STATUS_CANCELLED, EmploymentContract::STATUS_TERMINATED], true)) {
                throw ValidationException::withMessages(['contract' => __('contracts.confirm_closed')]);
            }
            $set = [];
            if (array_key_exists('time_basis', $terms) && $terms['time_basis'] !== null) {
                if ($c->work_model_key !== 'horaire' || ! in_array($terms['time_basis'], EmploymentContract::TIME_BASES, true)) {
                    throw ValidationException::withMessages(['time_basis' => __('contracts.unknown_time_basis')]);
                }
                $c->time_basis === null ? $set['time_basis'] = $terms['time_basis'] : throw ValidationException::withMessages(['time_basis' => __('contracts.already_set_use_amendment')]);
            }
            if (array_key_exists('establishment_id', $terms) && $terms['establishment_id'] !== null) {
                if (! Establishment::withoutGlobalScopes()->where('company_id', $c->company_id)->whereNull('archived_at')->whereKey((int) $terms['establishment_id'])->exists()) {
                    throw ValidationException::withMessages(['establishment_id' => __('contracts.unknown_establishment')]);
                }
                $c->establishment_id === null ? $set['establishment_id'] = (int) $terms['establishment_id'] : throw ValidationException::withMessages(['establishment_id' => __('contracts.already_set_use_amendment')]);
            }
            // C2.1 — the normalized category matching the contract's free-text one (the text is kept as it is)
            if (array_key_exists('category_ref_id', $terms) && $terms['category_ref_id'] !== null) {
                try {
                    \App\Modules\Workforce\UseCases\CreateContractUseCase::checkCategory((int) $terms['category_ref_id'], (int) $c->company_id);
                } catch (\DomainException $e) {
                    throw ValidationException::withMessages(['category_ref_id' => $e->getMessage()]);
                }
                $c->category_ref_id === null ? $set['category_ref_id'] = (int) $terms['category_ref_id'] : throw ValidationException::withMessages(['category_ref_id' => __('contracts.already_set_use_amendment')]);
            }
            // ADR-928 — who the person is for the convention : a FACT the company declares (it may correct it ; audited)
            if (! empty($terms['population']) && is_array($terms['population'])) {
                $meta = (array) ($c->metadata ?? []);
                $pop = (array) ($meta['population'] ?? []);
                $company = \App\Core\Models\Company::withoutGlobalScopes()->find($c->company_id);
                foreach ($terms['population'] as $k => $v) {
                    // MF-4 (C6) — the values the company's trade declares for this dimension (or the convention's own)
                    if (! is_string($k) || ! $company || ! in_array($v, PopulationSituation::choices($company, $c, $k), true)) {
                        throw ValidationException::withMessages(["population.$k" => __('contracts.unknown_population_value')]);
                    }
                    $pop[$k] = $v;
                    $pop['sources'][$k] = 'confirmed';
                }
                $pop['confirmed_by'] = $actor->id;
                $pop['confirmed_at'] = now()->toIso8601String();
                $meta['population'] = $pop;
                $set['metadata'] = $meta;
            }
            if ($set === []) {
                throw ValidationException::withMessages(['terms' => __('contracts.nothing_to_confirm')]);
            }
            $c->forceFill($set)->save();
            app(AuditLogger::class)->logCompany((int) $c->company_id, 'workforce.contract_terms_confirmed', 'employment_contract', (string) $c->id,
                ['diffAfter' => $set + ['employee_id' => $c->employee_id, 'by' => $actor->id]]);

            return $c;
        });
    }
}
