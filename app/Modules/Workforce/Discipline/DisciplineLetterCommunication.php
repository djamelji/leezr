<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Support\Facades\DB;

/**
 * ADR-970.2 — the communication state of a disciplinary letter, read from the facts already recorded (no new legal step) :
 *  - `internal_draft` : the letter is only PREPARED (case piece `prepared_letter`) : an internal project, never shown to the
 *    person (GeneratedDocumentAccess::withheldFromPerson, same rule) ;
 *  - `communicated`   : the letter has been recorded as communicated (convocation, sanction notification, cancellation),
 *    with the date of that communication when the case carries it (convocation sent, sanction notified, sanction cancelled),
 *    otherwise the date it was recorded.
 * Documents unrelated to a disciplinary case get no entry.
 */
final class DisciplineLetterCommunication
{
    public const INTERNAL_DRAFT = 'internal_draft';

    public const COMMUNICATED = 'communicated';

    /** case piece kind → what was communicated */
    private const COMMUNICATED_KINDS = ['convocation_letter' => 'convocation', 'letter' => 'sanction', 'cancellation_letter' => 'cancellation'];

    /**
     * @param  int[]  $documentIds  generated document ids
     * @return array<int, array{state: string, purpose: ?string, communicated_on: ?string}>
     */
    public static function forDocuments(int $companyId, array $documentIds): array
    {
        $documentIds = array_values(array_unique(array_filter(array_map('intval', $documentIds))));
        if ($documentIds === []) {
            return [];
        }
        $pieces = DB::table('workforce_discipline_case_documents as d')
            ->join('workforce_discipline_cases as c', 'c.id', '=', 'd.case_id')
            ->where('d.company_id', $companyId)->where('c.company_id', $companyId)
            ->whereIn('d.generated_document_id', $documentIds)
            ->orderBy('d.id')
            ->get(['d.generated_document_id', 'd.kind', 'd.case_id', 'd.created_at', 'c.convocation_sent_on'])
            ->groupBy('generated_document_id');
        if ($pieces->isEmpty()) {
            return [];
        }
        $sanctions = DB::table('workforce_discipline_sanctions')->where('company_id', $companyId)
            ->whereIn('case_id', $pieces->flatten(1)->pluck('case_id')->unique()->all())
            ->orderBy('id')->get(['case_id', 'notified_on', 'cancelled_at'])->keyBy('case_id');

        $out = [];
        foreach ($pieces as $docId => $rows) {
            $communicated = $rows->first(fn ($r) => isset(self::COMMUNICATED_KINDS[$r->kind]));
            if ($communicated === null) {
                $out[(int) $docId] = ['state' => self::INTERNAL_DRAFT, 'purpose' => null, 'communicated_on' => null];

                continue;
            }
            $purpose = self::COMMUNICATED_KINDS[$communicated->kind];
            $sanction = $sanctions->get($communicated->case_id);
            $on = match ($purpose) {
                'convocation' => $communicated->convocation_sent_on,
                'sanction' => $sanction?->notified_on,
                'cancellation' => $sanction?->cancelled_at,
            } ?? $communicated->created_at;
            $out[(int) $docId] = ['state' => self::COMMUNICATED, 'purpose' => $purpose, 'communicated_on' => $on ? substr((string) $on, 0, 10) : null];
        }

        return $out;
    }
}
