<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;

/**
 * ADR-931 (lot 8 of audit 923) — « Votre configuration » : ONE list for the company. Each parameter as the engines resolve
 * it for the company (value, origin, date, legal state, control — ReferenceConfiguration) and, on the same row, the
 * company's own setting when it has one (CompanyRuleSources : provenance, still compliant or not, new version in review,
 * the recommended value and « revert »). Inherited values follow validated changes by themselves ; lawful own settings are
 * kept ; nothing not validated is shown as compliant. Pure composition of the two existing readers.
 */
final class CompanyConfiguration
{
    public function __construct(private readonly ReferenceConfiguration $reference, private readonly CompanyRuleSources $sources) {}

    public function build(Company $company, ?int $establishmentId, ?string $category): array
    {
        $ref = $this->reference->build(['company' => $company, 'category' => $category, 'establishment_id' => $establishmentId]);
        $src = $this->sources->list($company, $establishmentId, $category);
        $own = collect($src['rules'])->keyBy('key');
        foreach ($ref['groups'] as $g => $rows) {
            foreach ($rows as $i => $row) {
                $s = $own[$row['key']] ?? null;
                if ($s && ($s['provenance'] === 'overridden' || ! $s['compliant'] || $s['pending_review'])) {
                    $ref['groups'][$g][$i]['customisation'] = array_intersect_key($s, array_flip(['provenance', 'compliant', 'pending_review', 'recommended', 'revertible', 'updated_at', 'scope']));
                }
            }
        }
        $ref['establishments'] = $src['establishments'];
        $ref['categories'] = $src['categories'];
        $ref['summary']['customised'] = $own->where('provenance', 'overridden')->count();
        $ref['summary']['not_compliant'] = $own->where('compliant', false)->count();

        return $ref;
    }
}
