<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Rules\RuleValueValidator;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Absences\AbsenceCategory;

/**
 * ADR-962.75 — the entries of `workforce.absence_type_catalog` are checked before a version is proposed or published
 * (ChatGPT review of ADR-962.73) : code (letters, digits, _ or -, 50 at most, unique), name, a known nature, accrual mode,
 * legal basis and applicability. An invalid catalog is refused with the list of its invalid entries.
 */
final class AbsenceTypeCatalogValidator implements RuleValueValidator
{
    public const LEGAL_BASES = ['statutory', 'collective_agreement', 'company_policy'];

    public const APPLICABILITIES = ['always', 'if_agreement', 'optional'];

    public function validate(array $value): void
    {
        $types = $value['types'] ?? null;
        if (! is_array($types) || ! array_is_list($types)) {
            throw new \InvalidArgumentException(__('market_rules.catalog_not_list'));
        }
        $errors = [];
        $seen = [];
        foreach ($types as $i => $e) {
            $code = is_array($e) ? (string) ($e['code'] ?? '') : '';
            $why = match (true) {
                ! is_array($e) => 'entry',
                ! preg_match('/^[A-Za-z0-9_\-]{1,50}$/', $code) => 'code',
                isset($seen[$code]) => 'duplicate',
                trim((string) ($e['name'] ?? '')) === '' || mb_strlen((string) $e['name']) > 100 => 'name',
                AbsenceCategory::tryFrom((string) ($e['category'] ?? '')) === null => 'category',
                ! in_array($e['accrual_mode'] ?? null, LeaveType::ACCRUAL_MODES, true) => 'accrual_mode',
                ! in_array($e['legal_basis'] ?? null, self::LEGAL_BASES, true) => 'legal_basis',
                ! in_array($e['applicability'] ?? null, self::APPLICABILITIES, true) => 'applicability',
                default => null,
            };
            $seen[$code] = true;
            if ($why) {
                $errors[] = '#'.($i + 1).($code !== '' ? " ($code)" : '').' : '.$why;
            }
        }
        if ($errors) {
            throw new \InvalidArgumentException(__('market_rules.catalog_invalid', ['entries' => implode(' ; ', $errors)]));
        }
    }
}
