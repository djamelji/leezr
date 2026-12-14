<?php

namespace App\Core\Documents;

use App\Core\Jobdomains\JobdomainGate;
use App\Core\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * M-D.3 (K3) — a system document type marked `sectoral` (e.g. FIMO, driver card) is offered to a company only when its
 * JobDomain proposes it (default documents) — a restaurant or a salon is never offered transport qualifications. What
 * the company already uses (an activation, explicit or not, or a document held) is never hidden by this filter : its
 * documents, history and access stay. Universal types (identity, driving licence, medical notice…) are not concerned.
 */
final class SectorDocuments
{
    public static function isSectoral(DocumentType $type): bool
    {
        return (bool) (($type->validation_rules ?? [])['sectoral'] ?? false);
    }

    /** @return \Closure(DocumentType): bool */
    public static function offeredTo(Company $company): \Closure
    {
        $proposed = null;
        $used = null;

        return function (DocumentType $type) use ($company, &$proposed, &$used): bool {
            if (! self::isSectoral($type)) {
                return true;
            }
            $proposed ??= array_column(JobdomainGate::defaultDocumentsFor((string) $company->jobdomain_key), 'code');
            if (in_array($type->code, $proposed, true)) {
                return true;
            }
            $used ??= DB::table('document_type_activations')->where('company_id', $company->id)->pluck('document_type_id')
                ->merge(DB::table('member_documents')->where('company_id', $company->id)->distinct()->pluck('document_type_id'))
                ->map(fn ($id) => (int) $id)->unique()->all();

            return in_array((int) $type->id, $used, true);
        };
    }

    public static function filter(Collection $types, Company $company): Collection
    {
        return $types->filter(self::offeredTo($company));
    }
}
