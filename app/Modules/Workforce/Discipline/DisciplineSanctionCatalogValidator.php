<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Rules\RuleValueValidator;

/**
 * ADR-962.81 — the entries of `workforce.discipline_sanctions` are checked before a version is proposed or published :
 * stable code, a nature (sanction / conservatory — a conservatory measure is never a sanction), a name, a gravity, the
 * interview requirement and the admitted notification modes. An invalid catalogue is refused with its invalid entries.
 */
final class DisciplineSanctionCatalogValidator implements RuleValueValidator
{
    public const KINDS = ['sanction', 'conservatory'];

    public const INTERVIEW = ['required', 'optional', 'not_applicable'];

    public const NOTIFICATION_MODES = ['hand_delivery_receipt', 'registered_mail'];

    public function validate(array $value): void
    {
        $entries = $value['sanctions'] ?? null;
        if (! is_array($entries) || ! array_is_list($entries) || $entries === []) {
            throw new \InvalidArgumentException(__('market_rules.catalog_not_list'));
        }
        $errors = [];
        $seen = [];
        foreach ($entries as $i => $e) {
            $code = is_array($e) ? (string) ($e['code'] ?? '') : '';
            $modes = is_array($e) ? ($e['notification_modes'] ?? null) : null;
            $why = match (true) {
                ! is_array($e) => 'entry',
                ! preg_match('/^[a-z0-9_]{1,50}$/', $code) => 'code',
                isset($seen[$code]) => 'duplicate',
                ! in_array($e['kind'] ?? null, self::KINDS, true) => 'kind',
                trim((string) ($e['name'] ?? '')) === '' || mb_strlen((string) $e['name']) > 100 => 'name',
                ! is_int($e['gravity'] ?? null) || $e['gravity'] < 0 || $e['gravity'] > 20 => 'gravity',
                ! in_array($e['interview'] ?? null, self::INTERVIEW, true) => 'interview',
                ($e['kind'] ?? null) === 'conservatory' && ($e['interview'] ?? null) !== 'not_applicable' => 'interview',
                ! is_array($modes) || $modes === [] || array_diff($modes, self::NOTIFICATION_MODES) !== [] => 'notification_modes',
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
